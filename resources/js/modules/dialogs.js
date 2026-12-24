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