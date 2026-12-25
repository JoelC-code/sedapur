// Foto kamera HP sering lebih dari 5 MB (batas bucket). Yang besar dikecilkan di browser dulu:
// upload lebih cepat dan tulisan di struk tetap terbaca.
const LARGE_FILE_BYTES = 1.5 * 1024 * 1024;
const MAX_EDGE_PX = 2400;
const JPEG_QUALITIES = [0.85, 0.7, 0.5];

export async function shrinkPhoto(file) {
    if (file.size <= LARGE_FILE_BYTES) return file;

    let bitmap;
    try {
        // Arah foto (EXIF) ikut diterapkan, jadi foto berdiri tidak menjadi miring.
        bitmap = await createImageBitmap(file, { imageOrientation: "from-image" });
    } catch {
        return file; // Format tidak dikenal browser: biarkan server yang menolak dengan pesan jelas.
    }

    const scale = Math.min(1, MAX_EDGE_PX / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement("canvas");
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);

    const context = canvas.getContext("2d");
    context.fillStyle = "#fff"; // PNG transparan tidak menjadi hitam di JPEG.
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();

    let smallest = file;
    for (const quality of JPEG_QUALITIES) {
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, "image/jpeg", quality));
        if (blob && blob.size < smallest.size) smallest = blob;
        if (smallest.size <= LARGE_FILE_BYTES) break;
    }

    if (smallest === file) return file;

    return new File([smallest], file.name.replace(/\.[^.]+$/, "") + ".jpg", { type: "image/jpeg" });
}
