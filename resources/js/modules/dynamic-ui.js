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

// Review scan: bar kapasitas mengikuti kulkas yang dipilih di "Simpan di".
document
    .querySelector("[data-capacity-select]")
    ?.addEventListener("change", (event) => {
        const bar = document.querySelector("[data-capacity-bar]");
        const option = event.target.selectedOptions[0];
        const perFridge = JSON.parse(option?.dataset.capacity || "null");
        const cap = perFridge ?? JSON.parse(bar?.dataset.total || "null");
        if (!bar || !cap) return;
        const full = cap.remaining === 0;
        bar.querySelector("[data-capacity-name]").textContent = perFridge
            ? option.textContent.trim()
            : "semua kulkas";
        bar.querySelector("[data-capacity-used]").textContent = `${cap.used}/${cap.max}`;
        bar.querySelector("[data-capacity-note]").textContent = full
            ? "Penuh — kurangi isi kulkas dulu"
            : `Dapat dimasukkan maks. ${cap.remaining} bahan`;
        bar.classList.toggle("bg-danger-soft", full);
        bar.classList.toggle("text-danger", full);
        bar.classList.toggle("font-semibold", full);
        bar.classList.toggle("bg-sand", !full);
        bar.classList.toggle("text-ink", !full);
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
    form.querySelector('[data-macro="calories"]').textContent = String(
        Math.round(Number(form.dataset.calories) * portions),
    );
    form.querySelector('[data-macro="protein"]').textContent = `${fmt(Number(form.dataset.protein) * portions)} g`;
    form.querySelector('[data-macro="carbs"]').textContent = `${fmt(Number(form.dataset.carbs) * portions)} g`;
    form.querySelector('[data-macro="fat"]').textContent = `${fmt(Number(form.dataset.fat) * portions)} g`;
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

// Angka yang diketik sendiri: sorot preset yang sama, atau tidak ada.
document.addEventListener("input", (event) => {
    if (event.target.name !== "fridge_capacity") return;
    event.target.form.querySelectorAll("[data-capacity-preset]").forEach((b) => {
        b.classList.toggle("is-active", b.dataset.capacityPreset === event.target.value);
    });
});