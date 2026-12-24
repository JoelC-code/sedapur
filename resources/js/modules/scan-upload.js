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