# tidebox-ml: the optional machine-learning service of Tidebox.
# docker build -t tidebox-ml ml/
# docker run -e TIDEBOX_ML_TOKEN=... -e TIDEBOX_ML_HOST=0.0.0.0 -p 127.0.0.1:8091:8091 tidebox-ml
# Platforms: linux/amd64 and linux/arm64. The base image is multi-arch, every
# dependency has a manylinux wheel for both (onnxruntime, opencv, tokenizers,
# numpy, pillow...: nothing compiles) and the model files are ONNX, the same
# on every platform.
FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    TIDEBOX_ML_MODELS_DIR=/models

RUN useradd --system --uid 10001 --home-dir /app tidebox-ml

WORKDIR /app
# Dependencies first, from pyproject.toml alone (an empty package stands in
# for the code), so a change to the code reuses this layer.
COPY pyproject.toml README.md ./
RUN mkdir tidebox_ml && touch tidebox_ml/__init__.py \
    && pip install --no-cache-dir . \
    && pip uninstall -y tidebox-ml \
    && rm -rf tidebox_ml build
COPY tidebox_ml ./tidebox_ml
# The faces models (YuNet MIT, SFace Apache 2.0, 39 MB) ship in the image,
# checked against their pinned SHA-256: the faces task works without
# anything in /models. A copy in /models/faces wins when present.
ENV TIDEBOX_ML_BUNDLED_MODELS_DIR=/opt/tidebox-ml/models
RUN pip install --no-cache-dir --no-deps . && rm -rf build \
    && tidebox-ml fetch-models /opt/tidebox-ml/models \
    && mkdir -p /models && chown tidebox-ml /models

USER tidebox-ml
VOLUME ["/models"]
EXPOSE 8091

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s \
    CMD python -c "import urllib.request,os; urllib.request.urlopen('http://127.0.0.1:' + os.environ.get('TIDEBOX_ML_PORT', '8091') + '/health', timeout=4)"

CMD ["tidebox-ml"]
