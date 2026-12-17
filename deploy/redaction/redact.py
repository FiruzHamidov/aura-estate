"""Local, stateless redaction. Input is a bounded batch of GD-generated JPEG previews."""
import base64
import hashlib
import json
from pathlib import Path
import sys

import cv2
import numpy as np
import onnxruntime as ort

ROOT = Path("/opt/aura-redaction")
DIGESTS = {
    "face_detection_yunet": "8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4",
    "object_detection_yolox": "c5c2d13e59ae883e6af3b45daea64af4833a4951c92d116ec270d9ddbe998063",
    "text": "d2a7720d45a54257208b1e13e36a8479894cb74155a5efe29462512d42f49da9",
}


def model(name):
    path = ROOT / (name + ".onnx")
    if hashlib.sha256(path.read_bytes()).hexdigest() != DIGESTS[name]:
        raise ValueError("Invalid model")
    return str(path)


def infer(session, image):
    data = np.ascontiguousarray(image.transpose(2, 0, 1)[None], dtype=np.float32)
    return session.run(None, {session.get_inputs()[0].name: data})[0]


class Redactor:
    def __init__(self):
        cv2.setNumThreads(1)
        opts = ort.SessionOptions()
        opts.intra_op_num_threads = opts.inter_op_num_threads = 1
        self.objects = ort.InferenceSession(model("object_detection_yolox"), opts)
        self.text = ort.InferenceSession(model("text"), opts)
        self.faces = cv2.FaceDetectorYN.create(model("face_detection_yunet"), "", (640, 640), 0.45)
        self.qr = cv2.QRCodeDetector()

    def clean(self, encoded):
        raw = base64.b64decode(encoded, validate=True)
        if len(raw) > 524288 or not raw.startswith(b"\xff\xd8"):
            return None
        image = cv2.imdecode(np.frombuffer(raw, np.uint8), cv2.IMREAD_COLOR)
        if image is None:
            return None
        h, w = image.shape[:2]
        if min(h, w) < 128 or max(h, w) > 512:
            return None
        scale = 640 / max(w, h)
        canvas = np.full((640, 640, 3), 114, np.uint8)
        cw, ch = round(w * scale), round(h * scale)
        canvas[:ch, :cw] = cv2.resize(image, (cw, ch))
        if self.faces.detect(canvas)[1] is not None or self.qr.detectMulti(canvas)[0]:
            return None
        # YOLOX uses objectness × class confidence. Reject the entire frame on
        # people, vehicles, books or screens rather than transmitting partial masks.
        pred = infer(self.objects, canvas)[0]
        if pred.shape != (8400, 85) or not np.isfinite(pred).all():
            raise ValueError("Invalid detections")
        scores = pred[:, 4:5] * pred[:, 5:]
        if scores[:, 0].max() >= .16 or scores[:, [2, 3, 5, 7, 62, 63, 67, 73]].max() >= .36:
            return None
        data = cv2.resize(canvas, (448, 448)).astype(np.float32) / 255
        prob = infer(self.text, (data - [.485, .456, .406]) / [.229, .224, .225])[0, 0]
        if not np.isfinite(prob).all():
            raise ValueError("Invalid text detection")
        regions = cv2.resize(prob, (640, 640))[:ch, :cw] > .18
        mask = cv2.resize(regions.astype(np.uint8), (w, h), interpolation=cv2.INTER_NEAREST)
        # DB predicts shrunken text cores. Cover complete lines, including
        # punctuation and the edges of the first and last glyphs.
        mask = cv2.dilate(mask, np.ones((5, 13), np.uint8))
        contours, _ = cv2.findContours(mask, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
        for contour in contours:
            x, y, width, height = cv2.boundingRect(contour)
            pad = max(9, int(min(height, width) * .85))
            cv2.rectangle(mask, (x-pad, y-pad), (x+width+pad, y+height+pad), 1, -1)
        if mask.mean() > .12:
            return None
        image[mask != 0] = 100
        image[:max(1, h // 20)] = 100
        image[-max(1, h // 10):] = 100
        ok, jpg = cv2.imencode(".jpg", image, [cv2.IMWRITE_JPEG_QUALITY, 82])
        return base64.b64encode(jpg).decode("ascii") if ok else None


if __name__ == "__main__":
    batch = json.load(sys.stdin)
    if not isinstance(batch, list) or not 1 <= len(batch) <= 12:
        raise ValueError("Invalid batch")
    worker = Redactor()
    json.dump([worker.clean(item) for item in batch], sys.stdout)
