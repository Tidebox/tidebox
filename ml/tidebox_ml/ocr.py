"""OCR: the text written in a picture (signs, receipts, scans, screenshots).

Engine: RapidOCR (Apache 2.0) with the PaddleOCR PP-OCRv6 small models
(Apache 2.0) that ship inside the rapidocr package, so there is nothing to
download: the models are loaded from the package folder, by explicit path,
which also keeps the engine from fetching anything at run time. The
recogniser reads Latin text with accents (Italian, English, the other
western languages) as well as Chinese and Japanese.

A picture gives a list of lines, top to bottom, each with its confidence
and its box in the picture's pixels; "text" is the lines joined with
newlines. Lines under MIN_SCORE, or with fewer than two letters and
digits, are dropped as noise.
"""

from __future__ import annotations

import importlib.util
import os
import threading
from pathlib import Path

from PIL import Image

DETECTOR = "PP-OCRv6_det_small.onnx"
RECOGNISER = "PP-OCRv6_rec_small.onnx"
CLASSIFIER = "ch_ppocr_mobile_v2.0_cls_mobile.onnx"
MODEL_NAME = "rapidocr:PP-OCRv6-small"

# Lines the recogniser is less sure of than this are dropped.
MIN_SCORE = 0.6
# Lines with fewer letters and digits than this are dropped as noise.
MIN_CHARACTERS = 2
# A picture with more lines than this keeps only the first ones.
MAX_LINES = 400
# Longest side the detector works on; larger pictures are scaled down.
MAX_SIDE = 2048


def _package_models() -> Path | None:
    spec = importlib.util.find_spec("rapidocr")

    if spec is None or spec.origin is None:
        return None

    return Path(spec.origin).parent / "models"


class Ocr:
    def __init__(self):
        self.folder = _package_models()
        self._lock = threading.Lock()
        self._engine = None

    def present(self) -> bool:
        return self.folder is not None and all(
            (self.folder / name).is_file() for name in (DETECTOR, RECOGNISER, CLASSIFIER)
        )

    def _load(self):
        with self._lock:
            if self._engine is None:
                from rapidocr import RapidOCR

                threads = int(os.environ.get("TIDEBOX_ML_THREADS", "0")) or min(4, os.cpu_count() or 1)
                self._engine = RapidOCR(params={
                    "Global.log_level": "error",
                    "Global.text_score": MIN_SCORE,
                    "Global.max_side_len": MAX_SIDE,
                    "EngineConfig.onnxruntime.intra_op_num_threads": threads,
                    "EngineConfig.onnxruntime.inter_op_num_threads": 1,
                    "Det.model_path": str(self.folder / DETECTOR),
                    "Rec.model_path": str(self.folder / RECOGNISER),
                    "Cls.model_path": str(self.folder / CLASSIFIER),
                })
        return self._engine

    def read(self, picture: Image.Image) -> dict:
        engine = self._load()

        # One picture at a time: the engine keeps state between its steps.
        with self._lock:
            output = engine(picture)

        lines = []

        for text, score, box in zip(output.txts or (), output.scores or (), output.boxes if output.boxes is not None else ()):
            text = " ".join(str(text).split())

            # A round shape read as "O", a stray "|": not text.
            if float(score) < MIN_SCORE or sum(ch.isalnum() for ch in text) < MIN_CHARACTERS:
                continue

            xs = [float(point[0]) for point in box]
            ys = [float(point[1]) for point in box]
            lines.append({
                "text": text,
                "score": round(float(score), 3),
                "box": [round(min(xs)), round(min(ys)), round(max(xs) - min(xs)), round(max(ys) - min(ys))],
            })

            if len(lines) >= MAX_LINES:
                break

        return {
            "model": MODEL_NAME,
            "lines": lines,
            "text": "\n".join(line["text"] for line in lines),
        }
