"""The tasks the service can run, and the models behind them.

Every task is listed, available or not, so Tidebox can show the owner
what exists and what is coming. A task is "available" when its code is
built and its model files are present in TIDEBOX_ML_MODELS_DIR,
"missing_models" when only the files are missing, "not_built" until the
phase that ships it.

Only models whose licence allows anyone to use and redistribute them,
commercial use included, may be added here (docs/plan/tidebox-ml.md).
"""

from __future__ import annotations

from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable

from PIL import Image

from .clip import FOLDER as CLIP_FOLDER, Clip
from .faces import FOLDER as FACES_FOLDER, Faces
from .ocr import Ocr


@dataclass
class Task:
    key: str
    # What the task returns, in a few words (for /v1/info).
    summary: str
    # Phase of docs/plan/tidebox-ml.md that ships it.
    phase: str
    # Models it needs: name, licence, source, folder.
    models: list[dict[str, str]] = field(default_factory=list)
    # Whether the model files are on disk.
    present: Callable[[], bool] | None = None
    # The function that runs it; None until the phase is built.
    run: Callable[[Image.Image], dict[str, Any]] | None = None

    def state(self) -> str:
        if self.run is None:
            return "not_built"

        return "available" if self.present is None or self.present() else "missing_models"


def build_tasks(models_dir: Path, bundled_dir: Path | None = None) -> tuple[dict[str, Task], Clip]:
    clip = Clip(models_dir)
    ocr = Ocr()
    faces = Faces(models_dir, bundled_dir)

    tasks = {
        "clip": Task(
            key="clip",
            summary="image embedding for search by content and similar shots",
            phase="P2",
            models=[{
                "name": "OpenCLIP xlm-roberta-base-ViT-B-32 (laion5b_s13b_b90k)",
                "licence": "MIT",
                "source": "https://huggingface.co/laion/CLIP-ViT-B-32-xlm-roberta-base-laion5B-s13B-b90k",
                "folder": CLIP_FOLDER,
            }],
            present=clip.present,
            run=clip.embed_image,
        ),
        "ocr": Task(
            key="ocr",
            summary="text found in the picture, line by line",
            phase="P3",
            models=[{
                "name": "PaddleOCR PP-OCRv6 small (detection, recognition) via RapidOCR",
                "licence": "Apache-2.0",
                "source": "https://github.com/RapidAI/RapidOCR",
                "folder": "(inside the rapidocr package)",
            }],
            present=ocr.present,
            run=ocr.read,
        ),
        "faces": Task(
            key="faces",
            summary="faces found: box, landmarks, a 128-number vector and a small picture each",
            phase="P4",
            models=[
                {
                    "name": "OpenCV Zoo YuNet (face_detection_yunet_2023mar)",
                    "licence": "MIT",
                    "source": "https://github.com/opencv/opencv_zoo/tree/main/models/face_detection_yunet",
                    "folder": FACES_FOLDER,
                },
                {
                    "name": "OpenCV Zoo SFace (face_recognition_sface_2021dec)",
                    "licence": "Apache-2.0",
                    "source": "https://github.com/opencv/opencv_zoo/tree/main/models/face_recognition_sface",
                    "folder": FACES_FOLDER,
                },
            ],
            present=faces.present,
            run=faces.find,
        ),
    }

    return tasks, clip
