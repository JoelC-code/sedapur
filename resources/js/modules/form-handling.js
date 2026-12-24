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

document.addEventListener("change", (event) => {
    if (event.target.matches("[data-autosubmit]")) event.target.form.requestSubmit();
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