"""Faces: where the faces are in a picture, and a vector for each one.

Models (both from the OpenCV Model Zoo, free to redistribute, commercial
use included; fetched by `tidebox-ml fetch-models` into <models>/faces/,
pinned by URL and SHA-256 in MODEL_FILES):

- detection: YuNet (face_detection_yunet_2023mar.onnx, MIT, 233 KB):
  a box, five landmarks (eyes, nose tip, mouth corners) and a score per
  face;
- recognition: SFace (face_recognition_sface_2021dec.onnx, Apache 2.0,
  39 MB): a 128-number vector of the face, aligned on its landmarks.
  Two faces of the same person have a cosine of about 0.36 or more
  (OpenCV's threshold); Tidebox groups them (app/Services/Ml/MlFaces.php).

InsightFace models, the usual choice of other photo apps, are not used:
their weights are for non-commercial research only.

Each face comes with a small square picture of it (WebP, CROP_SIZE px),
so Tidebox can show people without decoding the photo again.
"""

from __future__ import annotations

import base64
import hashlib
import io
import os
import threading
from pathlib import Path

import numpy as np
from PIL import Image

FOLDER = "faces"
DETECTOR = "face_detection_yunet_2023mar.onnx"
RECOGNISER = "face_recognition_sface_2021dec.onnx"
MODEL_NAME = "yunet-2023mar+sface-2021dec"

# Pinned downloads: Hugging Face mirrors of the OpenCV Model Zoo, at a
# fixed commit. The licence files travel with the weights.
_YUNET = "https://huggingface.co/opencv/face_detection_yunet/resolve/3cc26e7f1014a5ee5d74a42acee58bafc9d0a310/"
_SFACE = "https://huggingface.co/opencv/face_recognition_sface/resolve/3d7082438a6e4551e840c9b2bb60b71e8da4b524/"
MODEL_FILES = {
    DETECTOR: {
        "url": _YUNET + DETECTOR,
        "sha256": "8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4",
        "size": 232589,
    },
    "LICENSE-yunet": {
        "url": _YUNET + "LICENSE",
        "sha256": "c83b8120c50ccbd4c4f96edf53141bdd566ebb8f8e9227e415326aa1b1aba958",
        "size": 1085,
    },
    RECOGNISER: {
        "url": _SFACE + RECOGNISER,
        "sha256": "0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79",
        "size": 38696353,
    },
    "LICENSE-sface": {
        "url": _SFACE + "LICENSE",
        "sha256": "cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30",
        "size": 11358,
    },
}

# Faces the detector is less sure of than this are dropped.
MIN_SCORE = 0.8
# Faces smaller than this (shorter side of the box, in the pixels of the
# picture received) are dropped: too few pixels for a useful vector.
MIN_SIZE = 40
# At most this many faces per picture, largest first.
MAX_FACES = 40
# Longest side the detector works on; larger pictures are scaled down for
# detection only (the vector is taken from the full picture).
DETECT_SIDE = 1600
# The small picture of each face: square, this many pixels, the box
# grown by CROP_MARGIN around its centre.
CROP_SIZE = 160
CROP_MARGIN = 1.6


class Faces:
    def __init__(self, models_dir: Path, bundled_dir: Path | None = None):
        # The models folder first, then the copy shipped in the Docker
        # image (TIDEBOX_ML_BUNDLED_MODELS_DIR), when there is one.
        self.folders = [models_dir / FOLDER] + ([bundled_dir / FOLDER] if bundled_dir else [])
        self.folder = self.folders[0]
        self._lock = threading.Lock()
        self._detector = None
        self._recogniser = None

    @staticmethod
    def _complete(folder: Path) -> bool:
        return all(
            (folder / name).is_file() and (folder / name).stat().st_size == spec["size"]
            for name, spec in MODEL_FILES.items()
            if name.endswith(".onnx")
        )

    def present(self) -> bool:
        for folder in self.folders:
            if self._complete(folder):
                if self._detector is None:
                    self.folder = folder
                return True

        return False

    def _verify(self, name: str) -> str:
        path = self.folder / name
        digest = hashlib.sha256(path.read_bytes()).hexdigest()

        if digest != MODEL_FILES[name]["sha256"]:
            raise RuntimeError(f"{path} does not match its pinned SHA-256: fetch it again (tidebox-ml fetch-models).")

        return str(path)

    def _load(self):
        with self._lock:
            if self._detector is None:
                import cv2

                cv2.setNumThreads(int(os.environ.get("TIDEBOX_ML_THREADS", "0")) or min(4, os.cpu_count() or 1))
                self._recogniser = cv2.FaceRecognizerSF.create(self._verify(RECOGNISER), "")
                # The input size is set for each picture.
                self._detector = cv2.FaceDetectorYN.create(self._verify(DETECTOR), "", (320, 320), MIN_SCORE, 0.3, 5000)
        return self._detector, self._recogniser

    def find(self, picture: Image.Image) -> dict:
        detector, recogniser = self._load()

        # OpenCV works in BGR.
        full = np.asarray(picture, dtype=np.uint8)[:, :, ::-1].copy()
        height, width = full.shape[:2]
        scale = min(1.0, DETECT_SIDE / max(width, height))

        if scale < 1.0:
            import cv2

            small = cv2.resize(full, (max(1, round(width * scale)), max(1, round(height * scale))), interpolation=cv2.INTER_AREA)
        else:
            small = full

        # One picture at a time: the detector keeps its input size.
        with self._lock:
            detector.setInputSize((small.shape[1], small.shape[0]))
            _, found = detector.detect(small)

        rows = [] if found is None else [row.astype(np.float32) for row in found]
        faces = []

        for row in rows:
            # x, y, w, h, five landmarks (x, y), score; back to full pixels.
            row = row.copy()
            row[:14] /= scale
            x, y, w, h = (float(v) for v in row[:4])
            score = float(row[14])

            if score < MIN_SCORE or min(w, h) < MIN_SIZE:
                continue

            faces.append((w * h, row))

        faces.sort(key=lambda item: item[0], reverse=True)
        results = []

        for _, row in faces[:MAX_FACES]:
            with self._lock:
                aligned = recogniser.alignCrop(full, row)
                vector = recogniser.feature(aligned).reshape(-1)

            norm = float(np.linalg.norm(vector)) or 1.0
            x, y, w, h = (float(v) for v in row[:4])
            results.append({
                "box": [round(x), round(y), round(w), round(h)],
                "landmarks": [[round(float(row[4 + 2 * i]), 1), round(float(row[5 + 2 * i]), 1)] for i in range(5)],
                "score": round(float(row[14]), 3),
                "sharpness": round(self._sharpness(aligned), 1),
                "vector": [round(float(v), 6) for v in vector / norm],
                "crop": self._crop(picture, x, y, w, h),
            })

        return {"model": MODEL_NAME, "faces": results}

    @staticmethod
    def _sharpness(aligned: np.ndarray) -> float:
        """Variance of the Laplacian of the aligned face: low is blurred."""
        import cv2

        grey = cv2.cvtColor(aligned, cv2.COLOR_BGR2GRAY)

        return float(cv2.Laplacian(grey, cv2.CV_64F).var())

    @staticmethod
    def _crop(picture: Image.Image, x: float, y: float, w: float, h: float) -> str:
        """The face and a margin around it, square, as base64 WebP."""
        side = max(w, h) * CROP_MARGIN
        cx, cy = x + w / 2, y + h / 2
        left = max(0.0, cx - side / 2)
        top = max(0.0, cy - side / 2)
        right = min(float(picture.width), cx + side / 2)
        bottom = min(float(picture.height), cy + side / 2)
        # Keep it square at the picture's edges: the shorter side wins.
        side = min(right - left, bottom - top)
        left = min(max(0.0, cx - side / 2), picture.width - side)
        top = min(max(0.0, cy - side / 2), picture.height - side)
        crop = picture.crop((round(left), round(top), round(left + side), round(top + side)))
        crop = crop.resize((CROP_SIZE, CROP_SIZE), Image.Resampling.LANCZOS)
        out = io.BytesIO()
        crop.save(out, format="WEBP", quality=82, method=4)

        return base64.b64encode(out.getvalue()).decode("ascii")
