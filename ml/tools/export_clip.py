"""Export the multilingual CLIP model of tidebox-ml to ONNX.

Run once, by whoever prepares the model files (not by the service):

    python -m venv .venv-export
    .venv-export/bin/pip install torch --index-url https://download.pytorch.org/whl/cpu
    .venv-export/bin/pip install open_clip_torch==2.29.0 transformers==4.46.3 \
        onnx==1.17.0 onnxruntime==1.20.1 tokenizers
    .venv-export/bin/python tools/export_clip.py models/clip-xlmr-b32

Source: OpenCLIP "xlm-roberta-base-ViT-B-32", weights "laion5b_s13b_b90k"
(huggingface.co/laion/CLIP-ViT-B-32-xlm-roberta-base-laion5B-s13B-b90k),
MIT licence. Writes visual.onnx (fp32), textual.onnx (int8 weights, a
quarter of the size, for the search box), tokenizer.json, LICENSE and a
manifest.json with the SHA-256 of every file.
"""

from __future__ import annotations

import hashlib
import json
import sys
from pathlib import Path

import numpy as np
import open_clip
import torch
from onnxruntime.quantization import QuantType, quantize_dynamic

MODEL = "xlm-roberta-base-ViT-B-32"
PRETRAINED = "laion5b_s13b_b90k"
HF_REPO = "laion/CLIP-ViT-B-32-xlm-roberta-base-laion5B-s13B-b90k"
CONTEXT = 77

LICENSE = """The model weights in this folder are an ONNX export of OpenCLIP
"xlm-roberta-base-ViT-B-32" trained on LAION-5B ("laion5b_s13b_b90k"),
https://huggingface.co/laion/CLIP-ViT-B-32-xlm-roberta-base-laion5B-s13B-b90k

MIT License

Copyright (c) 2012-2021 Gabriel Ilharco, Mitchell Wortsman,
Nicholas Carlini, Rohan Taori, Achal Dave, Vaishaal Shankar,
John Miller, Hongseok Namkoong, Hannaneh Hajishirzi, Ali Farhadi,
Ludwig Schmidt

Permission is hereby granted, free of charge, to any person obtaining
a copy of this software and associated documentation files (the
"Software"), to deal in the Software without restriction, including
without limitation the rights to use, copy, modify, merge, publish,
distribute, sublicense, and/or sell copies of the Software, and to
permit persons to whom the Software is furnished to do so, subject to
the following conditions:

The above copyright notice and this permission notice shall be
included in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND,
EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF
MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND
NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE
LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION
OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION
WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.

The tokenizer (tokenizer.json) is the xlm-roberta-base tokenizer
distributed with the same model.
"""


class Textual(torch.nn.Module):
    def __init__(self, model):
        super().__init__()
        self.model = model

    def forward(self, input_ids):
        return self.model.encode_text(input_ids)


class Visual(torch.nn.Module):
    def __init__(self, model):
        super().__init__()
        self.model = model

    def forward(self, pixels):
        return self.model.encode_image(pixels)


def sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)
    return digest.hexdigest()


def main(out: Path) -> None:
    out.mkdir(parents=True, exist_ok=True)
    # The fused attention kernel has no ONNX form: use the plain one.
    torch.backends.mha.set_fastpath_enabled(False)
    model, _, _ = open_clip.create_model_and_transforms(MODEL, pretrained=PRETRAINED)
    model.eval()
    tokenizer = open_clip.get_tokenizer(MODEL)

    with torch.no_grad():
        torch.onnx.export(
            Visual(model), torch.zeros(1, 3, 224, 224), out / "visual.onnx",
            input_names=["pixels"], output_names=["embedding"],
            dynamic_axes={"pixels": {0: "batch"}, "embedding": {0: "batch"}},
            opset_version=17,
            dynamo=False,
        )
        ids = tokenizer(["una foto di un cane"])
        fp32 = out / "textual.fp32.onnx"
        torch.onnx.export(
            Textual(model), ids, fp32,
            input_names=["input_ids"], output_names=["embedding"],
            dynamic_axes={"input_ids": {0: "batch"}, "embedding": {0: "batch"}},
            opset_version=17,
            dynamo=False,
        )

    quantize_dynamic(str(fp32), str(out / "textual.onnx"), weight_type=QuantType.QInt8)
    fp32.unlink()
    for extra in out.glob("*.onnx.data"):
        extra.unlink()

    tokenizer.tokenizer.save_pretrained(str(out / "_hf"))
    (out / "_hf" / "tokenizer.json").replace(out / "tokenizer.json")
    for leftover in (out / "_hf").iterdir():
        leftover.unlink()
    (out / "_hf").rmdir()
    (out / "LICENSE").write_text(LICENSE, encoding="utf-8")

    # A quick check that the export agrees with PyTorch.
    import onnxruntime as ort

    image = torch.rand(1, 3, 224, 224)
    with torch.no_grad():
        want_img = model.encode_image(image).numpy()
        want_txt = model.encode_text(ids).numpy()
    got_img = ort.InferenceSession(str(out / "visual.onnx")).run(None, {"pixels": image.numpy()})[0]
    got_txt = ort.InferenceSession(str(out / "textual.onnx")).run(None, {"input_ids": ids.numpy()})[0]

    def cos(a, b):
        a, b = a[0], b[0]
        return float(np.dot(a, b) / (np.linalg.norm(a) * np.linalg.norm(b)))

    print(f"visual cosine to PyTorch: {cos(want_img, got_img):.5f}")
    print(f"textual cosine to PyTorch (int8): {cos(want_txt, got_txt):.5f}")

    manifest = {
        "name": "clip-xlmr-b32",
        "source": f"https://huggingface.co/{HF_REPO}",
        "openclip": {"model": MODEL, "pretrained": PRETRAINED},
        "licence": "MIT",
        "dimensions": int(got_img.shape[-1]),
        "context_length": CONTEXT,
        "files": {p.name: sha256(p) for p in sorted(out.iterdir()) if p.name != "manifest.json"},
    }
    (out / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
    print(json.dumps(manifest, indent=2))


if __name__ == "__main__":
    main(Path(sys.argv[1] if len(sys.argv) > 1 else "models/clip-xlmr-b32"))
