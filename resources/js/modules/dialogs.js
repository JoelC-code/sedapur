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

    // Klik di luar kotak dialog (backdrop) menutup dialog; klik di tepi dalamnya tidak.
    if (event.target instanceof HTMLDialogElement) {
        const box = event.target.getBoundingClientRect();
        const inside = event.clientX >= box.left && event.clientX <= box.right
            && event.clientY >= box.top && event.clientY <= box.bottom;
        if (!inside) event.target.close();
    }
});

// Dialog yang isiannya ditolak server dibuka lagi supaya pesannya terlihat.
document.querySelector("dialog[data-auto-open]")?.showModal();
