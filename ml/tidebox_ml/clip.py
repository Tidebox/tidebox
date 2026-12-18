"""CLIP: one vector per picture, one per search text, in the same space.

Model: OpenCLIP xlm-roberta-base-ViT-B-32 trained on LAION-5B (MIT),
exported to ONNX by tools/export_clip.py into <models>/clip-xlmr-b32/.
The text side is multilingual: "cane sulla spiaggia" finds dogs on beaches.

Vectors are 512 floats, L2-normalised, so the cosine of two vectors is
their dot product.
"""

from __future__ import annotations

import json
import os
import threading
from pathlib import Path

import numpy as np
from PIL import Image

FOLDER = "clip-xlmr-b32"
FILES = ["visual.onnx", "textual.onnx", "tokenizer.json", "manifest.json"]
SIZE = 224
MEAN = np.array([0.48145466, 0.4578275, 0.40821073], dtype=np.float32)
STD = np.array([0.26862954, 0.26130258, 0.27577711], dtype=np.float32)
CONTEXT = 77
PAD_ID = 1


class Clip:
    def __init__(self, models_dir: Path):
        self.folder = models_dir / FOLDER
        self._lock = threading.Lock()
        self._visual = None
        self._textual = None
        self._tokenizer = None

    def present(self) -> bool:
        return all((self.folder / name).is_file() for name in FILES)

    def model_name(self) -> str:
        try:
            manifest = json.loads((self.folder / "manifest.json").read_text(encoding="utf-8"))
            return f"{manifest['name']}:{manifest['openclip']['pretrained']}"
        except Exception:
            return FOLDER

    def _session(self, name: str):
        import onnxruntime as ort

        options = ort.SessionOptions()
        options.intra_op_num_threads = int(os.environ.get("TIDEBOX_ML_THREADS", "0")) or min(4, os.cpu_count() or 1)
        options.inter_op_num_threads = 1

        return ort.InferenceSession(str(self.folder / name), sess_options=options, providers=["CPUExecutionProvider"])

    def _load_visual(self):
        with self._lock:
            if self._visual is None:
                self._visual = self._session("visual.onnx")
        return self._visual

    def _load_textual(self):
        with self._lock:
            if self._textual is None:
                from tokenizers import Tokenizer

                tokenizer = Tokenizer.from_file(str(self.folder / "tokenizer.json"))
                tokenizer.enable_truncation(CONTEXT)
                tokenizer.enable_padding(length=CONTEXT, pad_id=PAD_ID, pad_token="<pad>")
                self._tokenizer = tokenizer
                self._textual = self._session("textual.onnx")
        return self._textual, self._tokenizer

    @staticmethod
    def pixels(picture: Image.Image) -> np.ndarray:
        """Shortest side to 224 (bicubic), centre crop, CLIP normalisation, NCHW."""
        width, height = picture.size
        scale = SIZE / min(width, height)
        resized = picture.resize(
            (max(SIZE, round(width * scale)), max(SIZE, round(height * scale))),
            Image.Resampling.BICUBIC,
        )
        left = (resized.width - SIZE) // 2
        top = (resized.height - SIZE) // 2
        crop = resized.crop((left, top, left + SIZE, top + SIZE))
        array = (np.asarray(crop, dtype=np.float32) / 255.0 - MEAN) / STD

        return array.transpose(2, 0, 1)[np.newaxis, :].astype(np.float32)

    @staticmethod
    def normalise(vector: np.ndarray) -> list[float]:
        vector = vector.astype(np.float32).reshape(-1)
        norm = float(np.linalg.norm(vector)) or 1.0

        return [round(float(x), 6) for x in vector / norm]

    def embed_image(self, picture: Image.Image) -> dict:
        session = self._load_visual()
        output = session.run(None, {"pixels": self.pixels(picture)})[0]

        return {"model": self.model_name(), "vector": self.normalise(output[0])}

    def embed_text(self, text: str) -> dict:
        session, tokenizer = self._load_textual()
        cleaned = " ".join(text.split())
        ids = np.array([tokenizer.encode(cleaned).ids], dtype=np.int64)
        output = session.run(None, {"input_ids": ids})[0]

        return {"model": self.model_name(), "vector": self.normalise(output[0])}
