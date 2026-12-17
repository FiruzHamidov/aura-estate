// Offline sanitization of GD-normalized previews. Run on a trusted macOS host.
import Foundation
import Vision
import ImageIO
import UniformTypeIdentifiers

func sanitize(_ url: URL, to target: URL) throws {
    guard let src = CGImageSourceCreateWithURL(url as CFURL, nil),
          let original = CGImageSourceCreateImageAtIndex(src, 0, nil),
          max(original.width, original.height) <= 512 else { throw CocoaError(.fileReadCorruptFile) }
    let w = original.width, h = original.height
    let faces = VNDetectFaceRectanglesRequest()
    let people = VNDetectHumanRectanglesRequest()
    people.upperBodyOnly = false
    let text = VNDetectTextRectanglesRequest()
    let ocr = VNRecognizeTextRequest()
    ocr.recognitionLevel = .accurate
    ocr.usesLanguageCorrection = false
    let codes = VNDetectBarcodesRequest()
    let requests: [VNRequest] = [faces, people, text, ocr, codes]
    try VNImageRequestHandler(cgImage: original).perform(requests)
    guard let ctx = CGContext(data:nil, width:w, height:h, bitsPerComponent:8, bytesPerRow:0,
        space:CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue)
        else { throw CocoaError(.fileReadCorruptFile) }
    ctx.draw(original, in:CGRect(x:0,y:0,width:w,height:h))
    ctx.setFillColor(gray:0.35,alpha:1)
    for request in requests {
        guard let results = request.results else { throw CocoaError(.fileReadUnknown) }
        for result in results {
            guard let detected = result as? VNDetectedObjectObservation else { throw CocoaError(.fileReadUnknown) }
            let rect = VNImageRectForNormalizedRect(detected.boundingBox, w, h)
            let pad = max(7, rect.height * 0.18)
            ctx.fill(rect.insetBy(dx:-pad,dy:-pad).integral)
        }
    }
    // Remove the usual watermark and footer area even if OCR misses the lettering.
    ctx.fill(CGRect(x:0,y:0,width:w,height:max(1,h/10)))
    guard let output = ctx.makeImage(),
          let dest = CGImageDestinationCreateWithURL(target as CFURL, UTType.jpeg.identifier as CFString, 1, nil)
        else { throw CocoaError(.fileWriteUnknown) }
    CGImageDestinationAddImage(dest, output, nil)
    guard CGImageDestinationFinalize(dest) else { throw CocoaError(.fileWriteUnknown) }
}

guard CommandLine.arguments.count == 2 else {
    fatalError("Expected private directory with source/ and empty clean/")
}
let root = URL(fileURLWithPath:CommandLine.arguments[1], isDirectory:true)
guard try FileManager.default.contentsOfDirectory(atPath: root.appendingPathComponent("clean").path).isEmpty else {
    throw CocoaError(.fileWriteFileExists)
}
for name in try FileManager.default.contentsOfDirectory(atPath:root.appendingPathComponent("source").path).sorted() where name.hasSuffix(".jpg") {
    try autoreleasepool {
        try sanitize(root.appendingPathComponent("source/"+name), to: root.appendingPathComponent("clean/"+name))
    }
}
