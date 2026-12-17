"""Run with the same isolated interpreter as the queue worker."""
import base64
import runpy
from pathlib import Path

import cv2
import numpy as np

redact = runpy.run_path(str(Path(__file__).with_name("redact.py")))["Redactor"]()


def jpeg(image):
    return base64.b64encode(cv2.imencode(".jpg", image)[1]).decode()


plain = np.full((384, 512, 3), 242, np.uint8)
assert redact.clean(jpeg(plain))
assert redact.clean(jpeg(plain[:48])) is None
cv2.putText(plain, "555 010 1234", (75, 190), cv2.FONT_HERSHEY_SIMPLEX, 1.3, (0, 0, 0), 3)
result = redact.clean(jpeg(plain))
if result:
    frame = cv2.imdecode(np.frombuffer(base64.b64decode(result), np.uint8), cv2.IMREAD_COLOR)
    assert frame[plain[:, :, 0] < 10].min() > 65, "Digits remain visible"
    assert frame[-20:].max() < 120
print("Redaction check passed. Synthetic digits masked or frame excluded.")
