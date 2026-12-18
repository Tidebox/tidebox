"""`tidebox-ml fetch-models [folder]`: download the model files that can be
downloaded as they are (today: the faces task), check each against its
pinned SHA-256, and put it in place.

The folder defaults to TIDEBOX_ML_MODELS_DIR (or models/ in the current
folder). Files already there with the right checksum are kept. A file is
written next to its final name first and renamed only once it matches,
so a broken download never replaces a good file.

The clip files are not downloaded: they are made once by
tools/export_clip.py (docs/ml.md). The OCR models come with the rapidocr
package.
"""

from __future__ import annotations

import hashlib
import os
import sys
import urllib.request
from pathlib import Path

from . import __version__
from .faces import FOLDER as FACES_FOLDER, MODEL_FILES as FACES_FILES

GROUPS = {FACES_FOLDER: FACES_FILES}


def _sha256(path: Path) -> str:
    digest = hashlib.sha256()

    with path.open("rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)

    return digest.hexdigest()


def _download(url: str, target: Path, sha256: str, size: int) -> None:
    partial = target.with_name(target.name + ".part")
    request = urllib.request.Request(url, headers={"User-Agent": f"tidebox-ml/{__version__}"})

    with urllib.request.urlopen(request, timeout=60) as response, partial.open("wb") as out:
        written = 0

        while True:
            block = response.read(1 << 20)

            if not block:
                break

            written += len(block)

            if written > size:
                raise RuntimeError(f"{url} is larger than expected ({size} bytes).")

            out.write(block)

    if _sha256(partial) != sha256:
        partial.unlink(missing_ok=True)
        raise RuntimeError(f"{url} does not match its pinned SHA-256.")

    os.replace(partial, target)


def fetch(models_dir: Path) -> int:
    failures = 0

    for folder, files in GROUPS.items():
        target_dir = models_dir / folder
        target_dir.mkdir(parents=True, exist_ok=True)

        for name, spec in files.items():
            target = target_dir / name

            if target.is_file() and target.stat().st_size == spec["size"] and _sha256(target) == spec["sha256"]:
                print(f"ok        {folder}/{name}")
                continue

            print(f"fetching  {folder}/{name} ({spec['size'] / 1_000_000:.1f} MB)")

            try:
                _download(spec["url"], target, spec["sha256"], spec["size"])
            except Exception as error:  # noqa: BLE001 - reported, the next file is tried
                failures += 1
                print(f"FAILED    {folder}/{name}: {error}", file=sys.stderr)
                continue

            print(f"ok        {folder}/{name}")

    return 1 if failures else 0


def main(argv: list[str]) -> int:
    folder = Path(argv[0]) if argv else Path(os.environ.get("TIDEBOX_ML_MODELS_DIR", "models"))

    return fetch(folder.resolve())
