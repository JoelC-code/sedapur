document.querySelectorAll("[data-code-input]").forEach((group) => {
    const boxes = [...group.querySelectorAll("input")];
    boxes.forEach((box, i) => {
        box.addEventListener("paste", (e) => {
            const chars = (e.clipboardData?.getData("text") ?? "")
                .toUpperCase()
                .replace(/[^A-Z0-9]/g, "");
            if (chars.length < 2) return;
            e.preventDefault();
            boxes.slice(i).forEach((target, j) => {
                target.value = chars[j] ?? "";
            });
            boxes[Math.min(i + chars.length, boxes.length) - 1].focus();
        });
        box.addEventListener("input", () => {
            box.value = box.value.toUpperCase().slice(-1);
            if (box.value && boxes[i + 1]) boxes[i + 1].focus();
        });
        box.addEventListener("keydown", (e) => {
            if (e.key === "Backspace" && !box.value && boxes[i - 1])
                boxes[i - 1].focus();
        });
    });
});

function showStatus(origin, message) {
    const status =
        origin
            .closest("section, form, div")
            ?.querySelector("[data-copy-status]") ??
        document.querySelector("[data-copy-status]");
    if (!status) return;
    status.textContent = message;
    clearTimeout(status.hideTimer);
    status.hideTimer = setTimeout(() => {
        status.textContent = "";
    }, 2500);
}

// Salin teks. navigator.clipboard hanya ada di HTTPS/localhost; selain itu pakai cara lama (textarea + execCommand).
async function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
        return;
    }
    const area = Object.assign(document.createElement("textarea"), {
        value: text,
        readOnly: true,
    });
    area.style.position = "fixed";
    area.style.opacity = "0";
    document.body.append(area);
    area.select();
    const copied = document.execCommand("copy");
    area.remove();
    if (!copied) throw new Error("copy failed");
}

document.addEventListener("click", async (event) => {
    const button = event.target.closest("[data-copy]");
    if (!button) return;
    try {
        await copyText(button.dataset.copy);
        showStatus(button, "Kode tersalin");
    } catch {
        showStatus(button, "Gagal menyalin, salin kodenya secara manual.");
    }
});

document.addEventListener("click", async (event) => {
    const button = event.target.closest("[data-share-text]");
    if (!button) return;
    const text = button.dataset.shareText;
    const url = button.dataset.shareUrl;
    const isTouch = window.matchMedia("(pointer: coarse)").matches;
    if (isTouch && navigator.share) {
        try {
            await navigator.share({ text, url });
        } catch {
            // Dibatalkan oleh user.
        }
        return;
    }
    window.open(
        `https://wa.me/?text=${encodeURIComponent(`${text}\n${url}`)}`,
        "_blank",
        "noopener",
    );
});