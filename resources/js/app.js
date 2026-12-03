import "./bootstrap";
import "./receipt-review";

// supabase-js hanya dimuat di halaman daftar belanja.
if (document.querySelector("[data-realtime-table]")) import("./realtime-list");

// Buka/tutup <dialog> lewat atribut data-open="id" dan data-close.
document.addEventListener("click", (event) => {
    const opener = event.target.closest("[data-open]");
    if (opener) {
        document.getElementById(opener.dataset.open)?.showModal();
        return;
    }

    const closer = event.target.closest("[data-close]");
    if (closer) {
        closer.closest("dialog")?.close();
        return;
    }

    // Klik di luar isi dialog (backdrop) menutup dialog.
    if (event.target instanceof HTMLDialogElement) {
        event.target.close();
    }
});

// Setelah foto struk dipilih dari kamera, unggah lalu lanjut ke layar "scan diproses".
// Setelah foto dipilih dari kamera (struk atau kulkas), unggah lalu lanjut ke layar "scan diproses".
document.addEventListener('change', async (event) => {
    const input = event.target;

    if (!input.matches('input[data-scan]') || !input.files?.length) {
        return;
    }

    const csrfToken = document.head.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

    if (!csrfToken) {
        alert('CSRF token tidak ditemukan.');
        return;
    }

    // Default 'receipt' dan 'struk' supaya input struk lama tetap jalan.
    const field = input.dataset.scanField || 'receipt';
    const label = input.dataset.scanLabel || 'struk';

    const formData = new FormData();
    formData.append(field, input.files[0]);

    // Layar "memproses": upload + baca AI bisa belasan detik. Dialog <dialog> ada di top layer,
    // jadi ditutup dulu supaya layar ini terlihat di atasnya.
    input.closest('dialog')?.close();
    const loading = document.createElement('div');
    loading.dataset.scanLoading = '';
    loading.setAttribute('role', 'status');
    loading.setAttribute('aria-live', 'polite');
    loading.className = 'fixed inset-0 z-50 grid place-items-center bg-ink/60 p-6';
    loading.innerHTML = `
        <div class="w-full max-w-xs rounded-3xl bg-white p-6 text-center shadow-lg">
            <span class="mx-auto block size-10 animate-spin rounded-full border-4 border-sand-dark border-t-brand" aria-hidden="true"></span>
            <p class="mt-4 font-bold">Memproses foto ${label}…</p>
            <p class="mt-1 text-sm text-muted">±30 detik. Jangan tutup halaman.</p>
        </div>`;
    document.body.append(loading);

    try {
        input.disabled = true;

        const response = await fetch(input.dataset.scan, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json',
            },
            body: formData,
        });

        const data = await response.json();

        if (data.redirect) {
            window.location.href = data.redirect;
            return;
        }

        if (!response.ok) {
            throw new Error(data.message || `Gagal mengunggah ${label}.`);
        }
    } catch (error) {
        console.error(`[Scan:${field}] Upload error:`, error);

        loading.remove();
        alert(error.message || `Terjadi kesalahan saat mengunggah ${label}.`);

        input.disabled = false;
        input.value = '';
    }
});

// Kotak kode undangan: pindah otomatis ke kotak berikutnya; kode yang di-paste dibagi ke semua kotak.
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

// Pilihan porsi & tab sederhana: tombol dalam [data-choice] saling eksklusif.
document.addEventListener("click", (event) => {
    const option = event.target.closest("[data-choice] > button");
    if (!option) return;
    const group = option.parentElement;
    group
        .querySelectorAll(":scope > button")
        .forEach((b) => b.classList.remove("is-active"));
    option.classList.add("is-active");
});

// Pesan singkat di [data-copy-status] terdekat (mis. "Kode tersalin"), hilang setelah 2,5 detik.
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

// Salin kode undangan.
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

// Bagikan undangan: di HP pakai menu share bawaan; di laptop buka WhatsApp Web.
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

// Form dengan [data-confirm] minta konfirmasi dulu (mis. mengeluarkan anggota).
// Form POST hanya terkirim sekali sampai halaman berganti: klik ganda pada "Pakai" tidak memakai dua kali.
// (Tombol tidak di-disable, karena tombol disabled tidak ikut mengirim name/value-nya.)
document.addEventListener("submit", (event) => {
    const form = event.target;
    const message = form.dataset?.confirm;
    if (message && !window.confirm(message)) {
        event.preventDefault();
        return;
    }
    if (form.method !== "post") return;
    if (form.dataset.submitting) {
        event.preventDefault();
        return;
    }
    form.dataset.submitting = "1";
    form.setAttribute("aria-busy", "true");
    const submitter = event.submitter ?? form.querySelector("button[data-loading-label]");
    if (submitter?.dataset?.loadingLabel) {
        submitter.dataset.originalLabel ??= submitter.textContent;
        submitter.textContent = submitter.dataset.loadingLabel;
    }
});

// Review scan: bar kapasitas mengikuti kulkas yang dipilih di "Simpan di".
document.querySelector("[data-capacity-select]")?.addEventListener("change", (event) => {
    const bar = document.querySelector("[data-capacity-bar]");
    const option = event.target.selectedOptions[0];
    const perFridge = JSON.parse(option?.dataset.capacity || "null");
    const cap = perFridge ?? JSON.parse(bar?.dataset.total || "null");
    if (!bar || !cap) return;
    const full = cap.remaining === 0;
    bar.querySelector("[data-capacity-name]").textContent = perFridge ? option.textContent.trim() : "semua kulkas";
    bar.querySelector("[data-capacity-used]").textContent = `${cap.used}/${cap.max}`;
    bar.querySelector("[data-capacity-note]").textContent = full ? "Penuh — kurangi isi kulkas dulu" : `Dapat dimasukkan maks. ${cap.remaining} bahan`;
    bar.classList.toggle("bg-danger-soft", full);
    bar.classList.toggle("text-danger", full);
    bar.classList.toggle("font-semibold", full);
    bar.classList.toggle("bg-sand", !full);
    bar.classList.toggle("text-ink", !full);
});

// Kembali lewat tombol Back (bfcache): form boleh dikirim lagi, layar "Memproses foto" dibuang.
window.addEventListener("pageshow", () => {
    document.querySelectorAll("[data-scan-loading]").forEach((el) => el.remove());
    document.querySelectorAll("input[data-scan]").forEach((input) => {
        input.disabled = false;
        input.value = "";
    });
    document.querySelectorAll("form[data-submitting]").forEach((form) => {
        delete form.dataset.submitting;
        form.removeAttribute("aria-busy");
        form.querySelectorAll("button[data-original-label]").forEach((btn) => {
            btn.textContent = btn.dataset.originalLabel;
        });
    });
});

// Tab sederhana di HP ([data-tab-target="id-panel"]).
document.addEventListener("click", (event) => {
    const button = event.target.closest("[data-tab-target]");
    if (!button) return;
    const targetId = button.dataset.tabTarget;
    document.querySelectorAll("[data-tab-panel]").forEach((panel) => {
        panel.classList.toggle("hidden", panel.id !== targetId);
    });
});

// Pilihan porsi pada dialog catat konsumsi resep: hitung ulang kalori & makro secara langsung.
document.addEventListener("click", (event) => {
    const button = event.target.closest("[data-portion-value]");
    if (!button) return;
    const form = button.closest("[data-portion-form]");
    if (!form) return;
    const portions = Number(button.dataset.portionValue);
    form.elements.portions.value = String(portions);
    const fmt = (val) => (Math.round(val * 10) / 10).toLocaleString("id-ID");
    form.querySelector('[data-macro="calories"]').textContent = String(Math.round(Number(form.dataset.calories) * portions));
    form.querySelector('[data-macro="protein"]').textContent = `${fmt(Number(form.dataset.protein) * portions)} g`;
    form.querySelector('[data-macro="carbs"]').textContent = `${fmt(Number(form.dataset.carbs) * portions)} g`;
    form.querySelector('[data-macro="fat"]').textContent = `${fmt(Number(form.dataset.fat) * portions)} g`;
});

// Toggle [data-autosubmit] langsung menyimpan form-nya, tanpa tombol Simpan.
document.addEventListener("change", (event) => {
    if (event.target.matches("[data-autosubmit]")) event.target.form.requestSubmit();
});

// Form tambah bahan [data-shelf-life]: tanggal kedaluwarsa mengikuti perkiraan umur simpan kategori
// (data-shelf-days) dihitung dari tanggal beli, sampai user mengubah tanggalnya sendiri.
document.addEventListener("change", (event) => {
    const form = event.target.closest("form[data-shelf-life]");
    if (!form) return;
    const expires = form.elements.expires_at;
    if (event.target === expires) {
        expires.dataset.touched = "1";
        return;
    }
    if (expires.dataset.touched) return;
    const category = form.querySelector("input[name=category]:checked");
    if (!category) return;
    const start = form.elements.purchased_at.value
        ? new Date(`${form.elements.purchased_at.value}T00:00:00`)
        : new Date();
    start.setDate(start.getDate() + Number(category.dataset.shelfDays));
    const pad = (n) => String(n).padStart(2, "0");
    expires.value = `${start.getFullYear()}-${pad(start.getMonth() + 1)}-${pad(start.getDate())}`;
    const hint = form.querySelector("[data-shelf-hint]");
    if (hint) {
        hint.textContent = `Tanggal kedaluwarsa diisi perkiraan sesuai kategori (${category.parentElement.textContent.trim()} ±${category.dataset.shelfDays} hari). Ubah bila kemasan menulis tanggal lain.`;
    }
});

// Slider "pakai" bahan [data-range-output]: tampilkan jumlah terpilih (koma desimal), "habis" di ujung kanan.
document.addEventListener("input", (event) => {
    const range = event.target.closest("input[type=range][data-range-output]");
    if (!range) return;
    const output = document.getElementById(range.dataset.rangeOutput);
    const grams = Number(range.dataset.gramsPerUnit) * Number(range.value);
    const amount = `${Number(range.value).toLocaleString("id-ID")} ${range.dataset.unit}${grams ? ` ≈ ${Math.round(grams).toLocaleString("id-ID")} g` : ""}`;
    output.textContent = range.value === range.max ? `${amount} (habis)` : amount;
});

// Pilihan preset kapasitas kulkas ([data-capacity-preset="50"]).
document.addEventListener("click", (event) => {
    const preset = event.target.closest("[data-capacity-preset]");
    if (!preset) return;
    const input = preset.closest("form")?.elements?.fridge_capacity;
    if (input) {
        input.value = preset.dataset.capacityPreset;
    }
});

// Daftarkan service worker untuk instalasi PWA, cache aset build, dan halaman offline.
if ("serviceWorker" in navigator) {
    window.addEventListener("load", () => {
        navigator.serviceWorker.register("/sw.js").catch(() => {
            // Diabaikan bila browser tidak mengizinkan SW (mis. HTTP non-localhost).
        });
    });
}
