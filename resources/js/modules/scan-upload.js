import { shrinkPhoto } from './shrink-photo';

// Pesan untuk user per status HTTP; pesan bawaan Laravel dan nginx berbahasa Inggris.
const ERROR_MESSAGES = {
    401: 'Sesi kamu sudah berakhir. Muat ulang halaman, lalu masuk lagi.',
    413: 'Foto terlalu besar. Pakai foto di bawah 5 MB.',
    419: 'Halaman sudah terlalu lama dibuka. Muat ulang halaman, lalu coba lagi.',
    422: 'Foto tidak bisa dipakai. Pakai foto JPG, PNG, atau WebP di bawah 5 MB.',
};

document.addEventListener('change', async (event) => {
    const input = event.target;

    if (!input.matches('input[data-scan]') || !input.files?.length) {
        return;
    }

    const csrfToken = document.head.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

    if (!csrfToken) {
        alert(ERROR_MESSAGES[419]);
        return;
    }

    // Default 'receipt' dan 'struk' supaya input struk lama tetap jalan.
    const field = input.dataset.scanField || 'receipt';
    const label = input.dataset.scanLabel || 'struk';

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
        const photo = await shrinkPhoto(input.files[0]);
        const formData = new FormData();
        formData.append(field, photo);

        input.disabled = true;

        const response = await fetch(input.dataset.scan, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json',
            },
            body: formData,
        });

        // Dialihkan = user sudah tidak di rumah ini. Muat ulang supaya server menjelaskan dan memindahkannya.
        if (response.redirected) {
            window.location.reload();
            return;
        }

        // Halaman error dari server bisa berupa HTML, bukan JSON.
        const data = await response.json().catch(() => ({}));

        if (data.redirect) {
            window.location.href = data.redirect;
            return;
        }

        if (response.status === 429) {
            // Retry-After dari Laravel dalam detik; tanpa header itu pakai batas penuh 10 menit.
            const minutes = Math.ceil((Number(response.headers.get('Retry-After')) || 600) / 60);
            showError(`Terlalu banyak foto dikirim. Tunggu sekitar ${minutes} menit, lalu coba lagi.`);
            return;
        }

        showError(ERROR_MESSAGES[response.status] ?? `Foto ${label} belum bisa diproses. Coba lagi sebentar.`);
    } catch (error) {
        console.error(`[Scan:${field}] Upload error:`, error);
        showError('Foto belum terkirim. Periksa koneksi internet, lalu coba lagi.');
    }

    function showError(message) {
        loading.remove();
        alert(message);

        input.disabled = false;
        input.value = '';
    }
});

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