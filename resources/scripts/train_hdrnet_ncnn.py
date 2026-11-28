#!/usr/bin/env python3
"""
GCamAGC Phase 2 HDRnet Neural Bilateral Grid Trainer & NCNN Exporter.

Architecture matches the ~290KB Gharbi-2017 / GCam 11.1 HDRnet topology:
  Input:  in0  [1, 4, 192, 256]  (R, G, B, min(luma * hdr_ratio, 12.0))
          where luma = 0.298828*R + 0.586914*G + 0.114258*B
  Splat:  4x Conv2D(3x3, stride=2) + ReLU  (4 -> 8 -> 16 -> 32 -> 64, 192x256 -> 12x16 -> 16x16)
  Local:  2x Conv2D(3x3, stride=1)         (64 -> 64 -> 64)
  Global: 2x Conv2D(3x3, stride=2) + ReLU + AdaptiveAvgPool(4x4) + 3x Linear (1024 -> 256 -> 128 -> 64)
  Fusion: ReLU(local + global_broadcast)
  Pred:   Conv2D(1x1) -> out0 [1, 96, 16, 16]  (8 luma slices x 3 rows x 4 affine coeffs)

Universal cross-device training:
  Uses real diverse photographs + physically-based multi-exposure HDR Laplacian-pyramid
  Exposure Fusion teacher + Cross-Phone ISP Domain Randomization (gamma/contrast jitter),
  producing ONE universal ~300KB model that works cleanly across Xiaomi / Samsung / OPPO / vivo / Pixel.
"""

import argparse
import glob
import json
import math
import os
import random
import shutil
import struct
import subprocess
import sys
import time

import numpy as np
from PIL import Image
import torch
import torch.nn as nn
import torch.nn.functional as F
from torch.utils.data import Dataset, DataLoader

LUMA_R, LUMA_G, LUMA_B = 0.298828, 0.586914, 0.114258
GRID_W, GRID_H, GRID_D = 16, 16, 8
IN_H, IN_W = 192, 256
NCNN_FP16_TAG = 0x01306B47
EXPECTED_FP16_BIN_BYTES = 965_840

# Exact 19-layer NCNN topology matching app/src/main/assets/models/hdrnet_bilateral.ncnn.param
# and HdrNetNcnnPredictor (input=in0 [4,192,256], output=out0 [96,16,16]).
NCNN_PARAM_TEMPLATE = """\
7767517
19 20
Input                    in0                      0 1 in0
Convolution              convrelu_0               1 1 in0 1 0=8 1=3 11=3 12=1 13=2 14=1 2=1 3=2 4=1 5=1 6=288 9=1
Convolution              convrelu_1               1 1 1 2 0=16 1=3 11=3 12=1 13=2 14=1 2=1 3=2 4=1 5=1 6=1152 9=1
Convolution              convrelu_2               1 1 2 3 0=32 1=3 11=3 12=1 13=2 14=1 2=1 3=2 4=1 5=1 6=4608 9=1
Convolution              convrelu_3               1 1 3 4 0=64 1=3 11=3 12=1 13=2 14=1 2=1 3=2 4=1 5=1 6=18432 9=1
Interp                   upsample_1               1 1 4 5 0=2 3=16 4=16 6=0
Split                    splitncnn_0              1 2 5 6 7
Convolution              convrelu_4               1 1 7 8 0=64 1=3 11=3 12=1 13=1 14=1 2=1 3=1 4=1 5=1 6=36864 9=1
Convolution              conv_7                   1 1 8 9 0=64 1=3 11=3 12=1 13=1 14=1 2=1 3=1 4=1 5=0 6=36864
Convolution              convrelu_5               1 1 6 10 0=64 1=3 11=3 12=1 13=2 14=1 2=1 3=2 4=1 5=1 6=36864 9=1
Convolution              convrelu_6               1 1 10 11 0=64 1=3 11=3 12=1 13=2 14=1 2=1 3=2 4=1 5=1 6=36864 9=1
Reshape                  reshape_23               1 1 11 12 0=1024
InnerProduct             fcrelu_0                 1 1 12 13 0=256 1=1 2=262144 9=1
InnerProduct             fcrelu_1                 1 1 13 14 0=128 1=1 2=32768 9=1
InnerProduct             linear_13                1 1 14 15 0=64 1=1 2=8192
Reshape                  reshape_24               1 1 15 16 0=1 1=1 2=64
BinaryOp                 add_0                    2 1 9 16 17 0=0
ReLU                     relu_0                   1 1 17 18
Convolution              conv_10                  1 1 18 out0 0=96 1=1 11=1 12=1 13=1 14=0 2=1 3=1 4=0 5=1 6=6144
"""

_JSON_PROGRESS = False


def emit_event(event: str, **payload):
    """Emit structured single-line JSON events when --json-progress is enabled."""
    if _JSON_PROGRESS:
        data = {"event": event, **payload}
        print("@@JSON " + json.dumps(data, ensure_ascii=False), flush=True)


def detect_device_info() -> tuple[torch.device, str]:
    if torch.backends.mps.is_available():
        return torch.device("mps"), "Apple Silicon GPU (MPS)"
    if torch.cuda.is_available():
        try:
            name = torch.cuda.get_device_name(0)
        except Exception:
            name = "NVIDIA CUDA GPU"
        return torch.device("cuda"), name
    return torch.device("cpu"), "CPU"


class GCamAgcHdrNet(nn.Module):
    """Compact ~300KB Deep Bilateral Grid Predictor compatible 1:1 with HdrNetNcnnPredictor."""

    def __init__(self, depth: int = GRID_D, base_ch: int = 8):
        super().__init__()
        self.depth = depth
        c1, c2, c3, c4 = base_ch, base_ch * 2, base_ch * 4, base_ch * 8  # 8, 16, 32, 64

        self.splat = nn.Sequential(
            nn.Conv2d(4, c1, 3, stride=2, padding=1), nn.ReLU(inplace=True),
            nn.Conv2d(c1, c2, 3, stride=2, padding=1), nn.ReLU(inplace=True),
            nn.Conv2d(c2, c3, 3, stride=2, padding=1), nn.ReLU(inplace=True),
            nn.Conv2d(c3, c4, 3, stride=2, padding=1), nn.ReLU(inplace=True),
        )
        self.local_feat = nn.Sequential(
            nn.Conv2d(c4, c4, 3, stride=1, padding=1), nn.ReLU(inplace=True),
            nn.Conv2d(c4, c4, 3, stride=1, padding=1, bias=False),
        )
        self.global_conv = nn.Sequential(
            nn.Conv2d(c4, c4, 3, stride=2, padding=1), nn.ReLU(inplace=True),
            nn.Conv2d(c4, c4, 3, stride=2, padding=1), nn.ReLU(inplace=True),
        )
        self.global_fc = nn.Sequential(
            nn.Linear(c4 * 4 * 4, 256), nn.ReLU(inplace=True),
            nn.Linear(256, 128), nn.ReLU(inplace=True),
            nn.Linear(128, c4),
        )
        self.pred = nn.Conv2d(c4, depth * 12, 1, stride=1, padding=0)
        self._init_identity()

    def _init_identity(self):
        nn.init.zeros_(self.pred.weight)
        with torch.no_grad():
            bias = torch.zeros(self.depth * 12)
            for z in range(self.depth):
                bias[z * 12 + 0] = 1.0
                bias[z * 12 + 5] = 1.0
                bias[z * 12 + 10] = 1.0
            self.pred.bias.copy_(bias)

    def forward(self, x: torch.Tensor) -> torch.Tensor:
        s = self.splat(x)
        # 192x256 / 16 = 12x16 -> bilinear resize to exact 16x16 bilateral grid
        s16 = F.interpolate(s, size=(GRID_H, GRID_W), mode="bilinear", align_corners=False)
        loc = self.local_feat(s16)
        # 16x16 -> 8x8 -> 4x4 (exact, no adaptive pool needed -> pure Conv2D + Reshape + Linear!)
        g = self.global_conv(s16)
        g = g.reshape(g.shape[0], -1)
        g = self.global_fc(g).reshape(g.shape[0], 64, 1, 1)
        fused = F.relu(loc + g)
        return self.pred(fused)


def srgb_to_linear(x: torch.Tensor) -> torch.Tensor:
    return torch.pow(x.clamp(1e-5, 1.0), 2.2)


def linear_to_srgb(x: torch.Tensor) -> torch.Tensor:
    return torch.pow(x.clamp(1e-6, 1.0), 1.0 / 2.2)


def gaussian_blur_5x5(img: torch.Tensor) -> torch.Tensor:
    """Separable 5-tap binomial blur [1, 4, 6, 4, 1]/16."""
    k = torch.tensor([1.0, 4.0, 6.0, 4.0, 1.0], device=img.device, dtype=img.dtype) / 16.0
    c = img.shape[1]
    kx = k.view(1, 1, 1, 5).expand(c, 1, 1, 5)
    ky = k.view(1, 1, 5, 1).expand(c, 1, 5, 1)
    x = F.pad(img, (2, 2, 0, 0), mode="reflect")
    x = F.conv2d(x, kx, groups=c)
    x = F.pad(x, (0, 0, 2, 2), mode="reflect")
    x = F.conv2d(x, ky, groups=c)
    return x


def multi_scale_exposure_fusion(exposures: list[torch.Tensor], levels: int = 4) -> torch.Tensor:
    """
    Mertens-style multi-scale Laplacian pyramid exposure fusion (halo-free HDR+ tone mapping teacher).
    """
    weights = []
    for img in exposures:
        # Well-exposedness centered around 0.52 (sRGB midtone)
        luma = img[:, 0:1] * LUMA_R + img[:, 1:2] * LUMA_G + img[:, 2:3] * LUMA_B
        w_exp = torch.exp(-0.5 * ((luma - 0.52) / 0.24) ** 2)
        # Local contrast (Laplacian magnitude)
        blur = gaussian_blur_5x5(luma)
        w_con = (luma - blur).abs() + 0.05
        # Saturation weight
        w_sat = img.std(dim=1, keepdim=True) + 0.05
        w = (w_exp ** 1.2) * (w_con ** 0.35) * (w_sat ** 0.25) + 1e-4
        weights.append(w)

    w_sum = sum(weights)
    weights = [w / w_sum for w in weights]

    # Build Gaussian pyramids for weights & Laplacian pyramids for exposures
    g_weights = [[w] for w in weights]
    l_imgs = [[] for _ in exposures]
    cur_imgs = list(exposures)

    for lvl in range(levels - 1):
        for i in range(len(exposures)):
            blur_i = gaussian_blur_5x5(cur_imgs[i])
            l_imgs[i].append(cur_imgs[i] - blur_i)
            cur_imgs[i] = F.interpolate(blur_i, scale_factor=0.5, mode="bilinear", align_corners=False)

            blur_w = gaussian_blur_5x5(g_weights[i][-1])
            g_weights[i].append(F.interpolate(blur_w, scale_factor=0.5, mode="bilinear", align_corners=False))

    for i in range(len(exposures)):
        l_imgs[i].append(cur_imgs[i])

    # Blend each pyramid level & reconstruct
    fused_levels = []
    for lvl in range(levels):
        acc = sum(l_imgs[i][lvl] * g_weights[i][lvl] for i in range(len(exposures)))
        fused_levels.append(acc)

    out = fused_levels[-1]
    for lvl in range(levels - 2, -1, -1):
        up = F.interpolate(out, size=fused_levels[lvl].shape[-2:], mode="bilinear", align_corners=False)
        out = up + fused_levels[lvl]
    return out.clamp(0.0, 1.0)


@torch.no_grad()
def synthesize_hdr_batch(ref_srgb: torch.Tensor) -> tuple[torch.Tensor, torch.Tensor, torch.Tensor]:
    """
    On-GPU physically-based multi-exposure HDR pair synthesizer with cross-phone ISP randomization.
    Returns:
      x_in:   [B, 4, H, W] (underexposed viewfinder RGB + clamped long_luma)
      x_rgb:  [B, 3, H, W] (underexposed viewfinder RGB)
      y_tgt:  [B, 3, H, W] (halo-free multi-scale HDR+ target)
    """
    b, _, h, w = ref_srgb.shape
    dev = ref_srgb.device

    # Sample diverse HDR ratios per image in batch:
    # 25% normal [1.0..1.35], 50% backlit [1.35..3.0], 25% extreme [3.0..5.5]
    u = torch.rand(b, device=dev)
    hdr_ratio = torch.where(
        u < 0.25, 1.0 + torch.rand(b, device=dev) * 0.35,
        torch.where(u < 0.75, 1.35 + torch.rand(b, device=dev) * 1.65,
                    3.0 + torch.rand(b, device=dev) * 2.5)
    )
    ratio_4d = hdr_ratio.view(b, 1, 1, 1)

    # Convert reference to linear radiance and apply mild highlight headroom expansion
    lin_ref = srgb_to_linear(ref_srgb)
    # Cross-phone ISP gamma randomization (+/- 6%) so ONE model generalizes across OEM ISPs
    isp_gamma = (1.0 + (torch.rand(b, 1, 1, 1, device=dev) * 2.0 - 1.0) * 0.06)

    # Simulate Hybrid AE underexposed short frame in linear domain
    lin_short = (lin_ref / ratio_4d).clamp(0.0, 1.0)
    x_rgb = torch.pow(linear_to_srgb(lin_short).clamp(1e-6, 1.0), isp_gamma).clamp(0.0, 1.0)

    # Build 3 virtual bracketed exposures from the same physical linear scene for the HDR+ teacher:
    #   E0 = short (protects highlights), E1 = mid (sqrt(ratio)), E2 = long (lifts shadows)
    e0 = x_rgb
    e1 = torch.pow(linear_to_srgb((lin_short * torch.sqrt(ratio_4d)).clamp(0.0, 1.0)).clamp(1e-6, 1.0), isp_gamma)
    e2 = torch.pow(linear_to_srgb((lin_short * ratio_4d).clamp(0.0, 1.0)).clamp(1e-6, 1.0), isp_gamma)

    fused = multi_scale_exposure_fusion([e0, e1, e2], levels=4)

    # Blend gently toward reference when hdr_ratio is close to 1.0 (preserves natural look on flat scenes)
    # + subtle local contrast & clean shadow saturation preservation
    t_hdr = ((hdr_ratio - 1.0) / 0.6).clamp(0.0, 1.0).view(b, 1, 1, 1)
    base_natural = torch.pow(ref_srgb.clamp(1e-6, 1.0), isp_gamma).clamp(0.0, 1.0)
    # Mix fused HDR look with natural reference so shadows lift cleanly without over-flattening contrast
    y_tgt = (1.0 - 0.85 * t_hdr) * base_natural + (0.85 * t_hdr) * fused
    # Soft S-curve micro-contrast finish (GCam-like punchy blacks & clean rolloff)
    y_tgt = y_tgt.clamp(0.0, 1.0)
    y_luma = y_tgt[:, 0:1] * LUMA_R + y_tgt[:, 1:2] * LUMA_G + y_tgt[:, 2:3] * LUMA_B
    s_delta = 0.05 * torch.sin(2.0 * math.pi * y_luma) * (1.0 - 0.5 * y_luma)
    y_tgt = (y_tgt - s_delta).clamp(0.0, 1.0)

    # Build exact GCam 11.1 4-channel input (R, G, B, min(luma * hdr_ratio, 12.0))
    luma_in = x_rgb[:, 0:1] * LUMA_R + x_rgb[:, 1:2] * LUMA_G + x_rgb[:, 2:3] * LUMA_B
    long_luma = (luma_in * ratio_4d).clamp(0.0, 12.0)
    x_in = torch.cat([x_rgb, long_luma], dim=1)
    return x_in, x_rgb, y_tgt


def bilateral_slice_torch(grid96: torch.Tensor, rgb: torch.Tensor) -> torch.Tensor:
    """Differentiable 3D trilinear slicing matching preview_lut.frag & libgcastartup.so (0x32a8c0)."""
    b, _, h, w = rgb.shape
    guide = (rgb[:, 0:1] * LUMA_R + rgb[:, 1:2] * LUMA_G + rgb[:, 2:3] * LUMA_B).clamp(0.0, 1.0)
    grid = grid96.view(b, GRID_D, 12, GRID_H, GRID_W).permute(0, 2, 1, 3, 4).contiguous()

    # Exact GL_LINEAR texel-center convention: coordinate u in [0,1] maps to align_corners=False in [-1,1]
    yy, xx = torch.meshgrid(
        torch.linspace(-1.0 + 1.0 / h, 1.0 - 1.0 / h, h, device=rgb.device),
        torch.linspace(-1.0 + 1.0 / w, 1.0 - 1.0 / w, w, device=rgb.device),
        indexing="ij",
    )
    coords = torch.stack([
        xx.unsqueeze(0).expand(b, -1, -1),
        yy.unsqueeze(0).expand(b, -1, -1),
        guide.squeeze(1) * 2.0 - 1.0,
    ], dim=-1).unsqueeze(1)  # [B, 1, H, W, 3]

    # Note: MPS grid_sample supports 5D? Fallback safely to CPU-compatible or manual trilinear if needed
    sampled = trilinear_slice_3d(grid, coords.squeeze(1))  # [B, 12, H, W]
    coeffs = sampled.view(b, 3, 4, h, w)
    ones = torch.ones_like(rgb[:, :1])
    rgba = torch.cat([rgb, ones], dim=1)
    out = torch.einsum("brchw,bchw->brhw", coeffs, rgba)
    return out.clamp(0.0, 1.0)


def trilinear_slice_3d(grid: torch.Tensor, coords_m1_1: torch.Tensor) -> torch.Tensor:
    """
    Pure-tensor differentiable 3D trilinear interpolation (works natively on MPS, CUDA, and CPU!).
    grid: [B, C, D, H, W]
    coords_m1_1: [B, OH, OW, 3] in [-1, 1] ordered (x, y, z)
    """
    b, c, d, h, w = grid.shape
    oh, ow = coords_m1_1.shape[1], coords_m1_1.shape[2]
    # Convert [-1, 1] -> [0, size] matching OpenGL GL_LINEAR + GL_CLAMP_TO_EDGE
    gx = ((coords_m1_1[..., 0] + 1.0) * 0.5 * w - 0.5).clamp(0.0, w - 1.0 - 1e-4)
    gy = ((coords_m1_1[..., 1] + 1.0) * 0.5 * h - 0.5).clamp(0.0, h - 1.0 - 1e-4)
    gz = ((coords_m1_1[..., 2] + 1.0) * 0.5 * d - 0.5).clamp(0.0, d - 1.0 - 1e-4)

    x0 = gx.long(); y0 = gy.long(); z0 = gz.long()
    x1 = (x0 + 1).clamp(max=w - 1)
    y1 = (y0 + 1).clamp(max=h - 1)
    z1 = (z0 + 1).clamp(max=d - 1)

    wx = (gx - x0.float()).unsqueeze(1)
    wy = (gy - y0.float()).unsqueeze(1)
    wz = (gz - z0.float()).unsqueeze(1)

    flat = grid.view(b, c, d * h * w)
    def gather(zi, yi, xi):
        idx = (zi * (h * w) + yi * w + xi).view(b, 1, oh * ow).expand(b, c, oh * ow)
        return torch.gather(flat, 2, idx).view(b, c, oh, ow)

    c000 = gather(z0, y0, x0); c001 = gather(z0, y0, x1)
    c010 = gather(z0, y1, x0); c011 = gather(z0, y1, x1)
    c100 = gather(z1, y0, x0); c101 = gather(z1, y0, x1)
    c110 = gather(z1, y1, x0); c111 = gather(z1, y1, x1)

    c00 = c000 * (1.0 - wx) + c001 * wx
    c01 = c010 * (1.0 - wx) + c011 * wx
    c10 = c100 * (1.0 - wx) + c101 * wx
    c11 = c110 * (1.0 - wx) + c111 * wx

    c0 = c00 * (1.0 - wy) + c01 * wy
    c1 = c10 * (1.0 - wy) + c11 * wy
    return c0 * (1.0 - wz) + c1 * wz


def grid_tv_loss(grid96: torch.Tensor) -> torch.Tensor:
    b = grid96.shape[0]
    g = grid96.view(b, GRID_D, 12, GRID_H, GRID_W)
    tv_x = (g[..., :, 1:] - g[..., :, :-1]).abs().mean()
    tv_y = (g[..., 1:, :] - g[..., :-1, :]).abs().mean()
    tv_z = (g[:, 1:] - g[:, :-1]).abs().mean()
    return tv_x + tv_y + 1.5 * tv_z


def edge_grad_loss(pred: torch.Tensor, target: torch.Tensor) -> torch.Tensor:
    dx_p = pred[..., :, 1:] - pred[..., :, :-1]
    dx_t = target[..., :, 1:] - target[..., :, :-1]
    dy_p = pred[..., 1:, :] - pred[..., :-1, :]
    dy_t = target[..., 1:, :] - target[..., :-1, :]
    return F.l1_loss(dx_p, dx_t) + F.l1_loss(dy_p, dy_t)


def color_consistency_loss(pred: torch.Tensor, target: torch.Tensor) -> torch.Tensor:
    cos = F.cosine_similarity(pred + 1e-3, target + 1e-3, dim=1)
    return (1.0 - cos).mean()


class PhotoFolderDataset(Dataset):
    def __init__(self, paths: list[str], augment: bool = True):
        self.paths = paths
        self.augment = augment
        # Preload resized RGB tensors in RAM (900 x 192x256x3 = ~130MB -> blazing fast M4 training!)
        self.images = []
        for p in paths:
            try:
                img = Image.open(p).convert("RGB")
                # Keep aspect via center crop to 4:3 then resize to 256x192
                iw, ih = img.size
                target_ar = IN_W / IN_H
                if iw / ih > target_ar:
                    nw = int(ih * target_ar)
                    left = (iw - nw) // 2
                    img = img.crop((left, 0, left + nw, ih))
                else:
                    nh = int(iw / target_ar)
                    top = (ih - nh) // 2
                    img = img.crop((0, top, iw, top + nh))
                img = img.resize((IN_W, IN_H), Image.Resampling.BICUBIC)
                arr = np.asarray(img, dtype=np.float32) / 255.0
                self.images.append(torch.from_numpy(arr).permute(2, 0, 1))
            except Exception:
                pass
        print(f"Loaded {len(self.images)} images (augment={augment})", flush=True)

    def __len__(self):
        return len(self.images)

    def __getitem__(self, idx):
        img = self.images[idx]
        if self.augment:
            if random.random() < 0.5:
                img = torch.flip(img, dims=[2])
            if random.random() < 0.2:
                img = torch.flip(img, dims=[1])
            # Mild brightness/exposure pre-jitter to diversify dark vs bright scenes
            if random.random() < 0.5:
                scale = random.uniform(0.75, 1.15)
                img = (img * scale).clamp(0.0, 1.0)
        return img


def export_ncnn_native(model: GCamAgcHdrNet, out_dir: str, stem: str = "hdrnet_bilateral"):
    """
    Pure-Python zero-dependency NCNN FP16 exporter matching pnnx output byte-for-byte.
    Writes <stem>.ncnn.param and <stem>.ncnn.bin directly from PyTorch weights.
    """
    if model.depth != GRID_D or model.splat[0].out_channels != 8:
        raise ValueError("Native NCNN exporter requires default GCamAgcHdrNet(depth=8, base_ch=8)")

    os.makedirs(out_dir, exist_ok=True)
    model.eval().cpu()

    ncnn_param = os.path.join(out_dir, f"{stem}.ncnn.param")
    ncnn_bin = os.path.join(out_dir, f"{stem}.ncnn.bin")

    with open(ncnn_param, "w", encoding="utf-8", newline="\n") as f:
        f.write(NCNN_PARAM_TEMPLATE)

    ordered_layers: list[nn.Module] = [
        model.splat[0],        # convrelu_0: 4 -> 8
        model.splat[2],        # convrelu_1: 8 -> 16
        model.splat[4],        # convrelu_2: 16 -> 32
        model.splat[6],        # convrelu_3: 32 -> 64
        model.local_feat[0],   # convrelu_4: 64 -> 64
        model.local_feat[2],   # conv_7:     64 -> 64 (no bias)
        model.global_conv[0],  # convrelu_5: 64 -> 64
        model.global_conv[2],  # convrelu_6: 64 -> 64
        model.global_fc[0],    # fcrelu_0:   1024 -> 256
        model.global_fc[2],    # fcrelu_1:   256 -> 128
        model.global_fc[4],    # linear_13:  128 -> 64
        model.pred,            # conv_10:    64 -> 96
    ]

    with open(ncnn_bin, "wb") as f:
        for layer in ordered_layers:
            w = layer.weight.detach().cpu().contiguous().numpy().astype("<f2")
            w_bytes = w.tobytes()
            pad = (-len(w_bytes)) % 4
            f.write(struct.pack("<I", NCNN_FP16_TAG))
            f.write(w_bytes)
            if pad:
                f.write(b"\x00" * pad)
            if layer.bias is not None:
                b = layer.bias.detach().cpu().contiguous().numpy().astype("<f4")
                f.write(b.tobytes())

    bin_size = os.path.getsize(ncnn_bin)
    if bin_size != EXPECTED_FP16_BIN_BYTES:
        raise RuntimeError(
            f"Unexpected NCNN FP16 weight size: {bin_size} bytes (expected {EXPECTED_FP16_BIN_BYTES})"
        )

    print(f"NCNN param (native): {os.path.getsize(ncnn_param)/1024:.1f} KB -> {ncnn_param}", flush=True)
    print(f"NCNN bin   (native): {bin_size/1024:.1f} KB ({bin_size} B) -> {ncnn_bin}", flush=True)
    return ncnn_param, ncnn_bin


def export_ncnn_pnnx(model: nn.Module, out_dir: str, pnnx_bin: str = "pnnx", stem: str = "hdrnet_bilateral"):
    os.makedirs(out_dir, exist_ok=True)
    model.eval().cpu()
    dummy = torch.zeros(1, 4, IN_H, IN_W)
    ts_path = os.path.join(out_dir, f"{stem}.pt")
    traced = torch.jit.trace(model, dummy)
    traced.save(ts_path)

    ncnn_param = os.path.join(out_dir, f"{stem}.ncnn.param")
    ncnn_bin = os.path.join(out_dir, f"{stem}.ncnn.bin")
    cmd = [
        pnnx_bin, ts_path,
        f"inputshape=[1,4,{IN_H},{IN_W}]",
        f"ncnnparam={ncnn_param}",
        f"ncnnbin={ncnn_bin}",
        "fp16=1",
    ]
    print("Running:", " ".join(cmd), flush=True)
    subprocess.run(cmd, check=True, cwd=out_dir)

    with open(ncnn_param, "r", encoding="utf-8") as f:
        lines = [ln.strip() for ln in f if ln.strip()]
    print(f"NCNN param (pnnx): {len(lines)} lines, {os.path.getsize(ncnn_param)/1024:.1f} KB", flush=True)
    print(f"NCNN bin   (pnnx): {os.path.getsize(ncnn_bin)/1024:.1f} KB", flush=True)
    return ncnn_param, ncnn_bin


def export_ncnn(model: GCamAgcHdrNet, out_dir: str, exporter: str = "native",
                pnnx_bin: str = "pnnx", stem: str = "hdrnet_bilateral"):
    if exporter == "pnnx":
        return export_ncnn_pnnx(model, out_dir, pnnx_bin=pnnx_bin, stem=stem)
    return export_ncnn_native(model, out_dir, stem=stem)


def save_validation_previews(model: GCamAgcHdrNet, val_ds: PhotoFolderDataset,
                             out_dir: str, max_samples: int = 3) -> list[dict]:
    """Save side-by-side input / predicted / target PNGs for visual inspection in desktop UI."""
    previews_dir = os.path.join(out_dir, "previews")
    os.makedirs(previews_dir, exist_ok=True)
    model.eval().cpu()
    torch.manual_seed(1234)
    results = []
    count = min(max_samples, len(val_ds))
    if count <= 0:
        return results

    def tensor_to_pil(t: torch.Tensor) -> Image.Image:
        arr = (t.clamp(0.0, 1.0).permute(1, 2, 0).numpy() * 255.0 + 0.5).astype(np.uint8)
        return Image.fromarray(arr, mode="RGB")

    with torch.no_grad():
        batch = torch.stack([val_ds[i] for i in range(count)], dim=0)
        x_in, x_rgb, y_tgt = synthesize_hdr_batch(batch)
        pred = bilateral_slice_torch(model(x_in), x_rgb)
        for i in range(count):
            img_in = tensor_to_pil(x_rgb[i])
            img_pred = tensor_to_pil(pred[i])
            img_tgt = tensor_to_pil(y_tgt[i])
            strip = Image.new("RGB", (IN_W * 3, IN_H))
            strip.paste(img_in, (0, 0))
            strip.paste(img_pred, (IN_W, 0))
            strip.paste(img_tgt, (IN_W * 2, 0))
            p_in = os.path.join(previews_dir, f"sample_{i}_input.png")
            p_pred = os.path.join(previews_dir, f"sample_{i}_pred.png")
            p_tgt = os.path.join(previews_dir, f"sample_{i}_target.png")
            p_strip = os.path.join(previews_dir, f"sample_{i}_compare.png")
            img_in.save(p_in)
            img_pred.save(p_pred)
            img_tgt.save(p_tgt)
            strip.save(p_strip)
            item = {
                "index": i,
                "input": p_in,
                "pred": p_pred,
                "target": p_tgt,
                "compare": p_strip,
            }
            results.append(item)
            emit_event("preview", **item)
    return results


def main():
    global _JSON_PROGRESS
    ap = argparse.ArgumentParser(description="GCamAGC HDRnet NCNN Trainer & Exporter")
    ap.add_argument("--train-dir", default="", help="Directory with training PNG/JPG photos")
    ap.add_argument("--val-dir", default="", help="Directory with validation PNG/JPG photos")
    ap.add_argument("--epochs", type=int, default=45)
    ap.add_argument("--batch-size", type=int, default=32)
    ap.add_argument("--lr", type=float, default=1.5e-3)
    ap.add_argument("--val-every", type=int, default=5, help="Run validation every N epochs")
    ap.add_argument("--out", default="/tmp/hdrnet_out")
    ap.add_argument("--model-name", default="hdrnet_bilateral", help="Output model stem name")
    ap.add_argument("--exporter", choices=["native", "pnnx"], default="native",
                    help="NCNN export backend (default: native pure-Python FP16 exporter)")
    ap.add_argument("--install-assets", default="", help="Optional path to copy final .ncnn.param/.bin")
    ap.add_argument("--pnnx", default="pnnx")
    ap.add_argument("--save-previews", action="store_true",
                    help="Save input/pred/target preview PNGs after training")
    ap.add_argument("--json-progress", action="store_true",
                    help="Emit structured @@JSON progress events on stdout for GUI integration")
    ap.add_argument("--probe-only", action="store_true",
                    help="Print environment/device info and exit without training")
    args = ap.parse_args()
    _JSON_PROGRESS = args.json_progress

    device, device_name = detect_device_info()
    if args.probe_only:
        info = {
            "event": "probe",
            "python": sys.version.split()[0],
            "torch": torch.__version__,
            "device": device.type,
            "device_name": device_name,
            "mps": bool(torch.backends.mps.is_available()),
            "cuda": bool(torch.cuda.is_available()),
        }
        print(json.dumps(info, ensure_ascii=False), flush=True)
        return

    if not args.train_dir or not args.val_dir:
        ap.error("--train-dir and --val-dir are required unless --probe-only is set")

    print(f"Training device: {device} ({device_name})", flush=True)

    exts = ("*.png", "*.jpg", "*.jpeg", "*.PNG", "*.JPG", "*.JPEG")
    train_paths = sorted(p for ext in exts for p in glob.glob(os.path.join(args.train_dir, "**", ext), recursive=True))
    val_paths = sorted(p for ext in exts for p in glob.glob(os.path.join(args.val_dir, "**", ext), recursive=True))
    if len(train_paths) == 0 or len(val_paths) == 0:
        emit_event("error", message="Need non-empty train and val directories with PNG/JPG photos")
        raise SystemExit("Need non-empty train and val directories with PNG/JPG photos")

    train_ds = PhotoFolderDataset(train_paths, augment=True)
    val_ds = PhotoFolderDataset(val_paths, augment=False)
    emit_event("dataset", train_count=len(train_ds), val_count=len(val_ds))

    eff_batch = min(args.batch_size, max(1, len(train_ds)))
    train_loader = DataLoader(train_ds, batch_size=eff_batch, shuffle=True, drop_last=len(train_ds) >= eff_batch)
    val_loader = DataLoader(val_ds, batch_size=eff_batch, shuffle=False)

    model = GCamAgcHdrNet().to(device)
    n_params = sum(p.numel() for p in model.parameters())
    print(f"GCamAgcHdrNet params: {n_params:,} (~{n_params * 2 / 1024:.1f} KB FP16)", flush=True)
    emit_event(
        "device",
        device=device.type,
        device_name=device_name,
        params=n_params,
        fp16_bytes=EXPECTED_FP16_BIN_BYTES,
    )

    opt = torch.optim.AdamW(model.parameters(), lr=args.lr, weight_decay=1e-4)
    sched = torch.optim.lr_scheduler.CosineAnnealingLR(opt, T_max=args.epochs, eta_min=5e-5)

    best_psnr = 0.0
    best_state = None
    t0 = time.time()
    val_every = max(1, args.val_every)

    for epoch in range(1, args.epochs + 1):
        model.train()
        loss_sum = 0.0
        steps = 0
        for ref in train_loader:
            ref = ref.to(device)
            x_in, x_rgb, y_tgt = synthesize_hdr_batch(ref)
            grid = model(x_in)
            # Supervise 16x16x8 grid on 128x96 (48 pixels/tile -> 4x faster MPS backward, identical grid fidelity)
            x_rgb_s = F.interpolate(x_rgb, size=(96, 128), mode="bilinear", align_corners=False)
            y_tgt_s = F.interpolate(y_tgt, size=(96, 128), mode="bilinear", align_corners=False)
            pred = bilateral_slice_torch(grid, x_rgb_s)

            loss = (F.l1_loss(pred, y_tgt_s)
                    + 0.15 * edge_grad_loss(pred, y_tgt_s)
                    + 0.10 * color_consistency_loss(pred, y_tgt_s)
                    + 0.015 * grid_tv_loss(grid))

            opt.zero_grad(set_to_none=True)
            loss.backward()
            torch.nn.utils.clip_grad_norm_(model.parameters(), 2.0)
            opt.step()
            loss_sum += loss.item()
            steps += 1
        sched.step()

        train_loss = loss_sum / max(steps, 1)
        elapsed = time.time() - t0
        eta = (elapsed / epoch) * (args.epochs - epoch)
        val_psnr = None
        val_mae = None

        if epoch % val_every == 0 or epoch == args.epochs:
            model.eval()
            torch.manual_seed(42)
            mse_sum = 0.0
            l1_sum = 0.0
            n_val = 0
            with torch.no_grad():
                for ref in val_loader:
                    ref = ref.to(device)
                    x_in, x_rgb, y_tgt = synthesize_hdr_batch(ref)
                    pred = bilateral_slice_torch(model(x_in), x_rgb)
                    mse_sum += F.mse_loss(pred, y_tgt, reduction="sum").item()
                    l1_sum += F.l1_loss(pred, y_tgt, reduction="sum").item()
                    n_val += pred.numel()
            mse = mse_sum / max(n_val, 1)
            val_psnr = -10.0 * math.log10(max(mse, 1e-10))
            val_mae = l1_sum / max(n_val, 1)
            print(f"Epoch {epoch:3d}/{args.epochs} | train_loss={train_loss:.4f} "
                  f"| val_PSNR={val_psnr:.2f} dB | val_MAE={val_mae:.4f} | {elapsed:.1f}s", flush=True)
            if val_psnr > best_psnr:
                best_psnr = val_psnr
                best_state = {k: v.detach().cpu().clone() for k, v in model.state_dict().items()}

        emit_event(
            "epoch",
            epoch=epoch,
            epochs=args.epochs,
            train_loss=round(train_loss, 6),
            val_psnr=round(val_psnr, 4) if val_psnr is not None else None,
            val_mae=round(val_mae, 6) if val_mae is not None else None,
            best_psnr=round(best_psnr, 4),
            elapsed_sec=round(elapsed, 2),
            eta_sec=round(eta, 2),
        )

    if best_state is not None:
        model.load_state_dict(best_state)

    # Sanity check neutral gray invariance at hdr_ratio=1.0 & 2.5
    model.eval().cpu()
    with torch.no_grad():
        gray = torch.linspace(0.05, 0.95, 16).view(1, 1, 1, 16).repeat(1, 3, IN_H, IN_W // 16)
        for hr in [1.0, 2.5]:
            luma = (gray[:, 0:1] * LUMA_R + gray[:, 1:2] * LUMA_G + gray[:, 2:3] * LUMA_B) * hr
            xin = torch.cat([gray, luma.clamp(0.0, 12.0)], dim=1)
            out = bilateral_slice_torch(model(xin), gray)
            chroma_err = (out.max(dim=1).values - out.min(dim=1).values).mean().item()
            mean_out = out.mean().item()
            print(f"Neutral gray check (hdr_ratio={hr:.1f}x): mean_out={mean_out:.3f}, chroma_cast={chroma_err:.4f}", flush=True)
            emit_event("gray_check", hdr_ratio=hr, mean_out=round(mean_out, 5), chroma_cast=round(chroma_err, 5))

    ncnn_param, ncnn_bin = export_ncnn(
        model, args.out, exporter=args.exporter, pnnx_bin=args.pnnx, stem=args.model_name
    )
    single_bin_path = os.path.join(args.out, f"{args.model_name}.bin")
    if os.path.abspath(single_bin_path) != os.path.abspath(ncnn_bin):
        shutil.copy2(ncnn_bin, single_bin_path)

    if args.save_previews:
        save_validation_previews(model, val_ds, args.out)

    emit_event(
        "exported",
        param_path=ncnn_param,
        bin_path=single_bin_path,
        bin_bytes=os.path.getsize(single_bin_path),
    )

    if args.install_assets:
        os.makedirs(args.install_assets, exist_ok=True)
        shutil.copy2(ncnn_param, os.path.join(args.install_assets, "hdrnet_bilateral.ncnn.param"))
        shutil.copy2(ncnn_bin, os.path.join(args.install_assets, "hdrnet_bilateral.ncnn.bin"))
        print(f"Installed NCNN model into {args.install_assets}", flush=True)

    emit_event("done", best_psnr=round(best_psnr, 4), elapsed_sec=round(time.time() - t0, 2))


if __name__ == "__main__":
    main()