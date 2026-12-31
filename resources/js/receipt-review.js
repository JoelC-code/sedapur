// Halaman "Cek hasil scan" (form[data-receipt-review]): total per baris, total belanja,
// jumlah bahan yang disimpan, peringatan angka tidak wajar, serta berat dan tanggal kedaluwarsa otomatis.
// Harga satuan dipakai apa adanya: normalisasi Rupiah sudah dilakukan di server.

const SUSPICIOUS_QUANTITY = 100;
const SUSPICIOUS_TOTAL = 1_000_000;

const toNumber = (input) => {
    const value = parseFloat(String(input?.value ?? "").replace(",", "."));
    return Number.isFinite(value) ? value : 0;
};

const rupiah = (value) =>
    `Rp ${new Intl.NumberFormat("id-ID", { maximumFractionDigits: 0 }).format(value)}`;

function initReceiptReview() {
    const form = document.querySelector("form[data-receipt-review]");
    if (!form) return;

    const shelfDays = JSON.parse(form.dataset.shelfDays || "{}");
    const measuredUnits = JSON.parse(form.dataset.measuredUnits || "[]");
    const items = [...form.querySelectorAll("[data-receipt-item]")];

    const refresh = () => {
        let sum = 0;
        let count = 0;

        for (const item of items) {
            const checkbox = item.querySelector('input[type="checkbox"]');
            if (!checkbox) continue;

            const quantity = toNumber(item.querySelector("[data-receipt-qty]"));
            const total = Math.round(quantity * toNumber(item.querySelector("[data-receipt-price]")));

            item.querySelector("[data-receipt-total]").textContent = rupiah(total);
            item.querySelector("[data-receipt-warning]")
                ?.classList.toggle("hidden", !(quantity > SUSPICIOUS_QUANTITY || total > SUSPICIOUS_TOTAL));
            item.classList.toggle("opacity-60", !checkbox.checked);
            // Baris yang tidak dicentang tidak disimpan, jadi isiannya tidak wajib.
            item.querySelectorAll("[data-receipt-required]").forEach((input) => {
                input.required = checkbox.checked;
            });

            if (checkbox.checked) {
                sum += total;
                count += 1;
            }
        }

        form.querySelector("[data-receipt-sum]").textContent = rupiah(sum);
        form.querySelector("[data-receipt-count]").textContent = count;
        form.querySelector("[data-receipt-submit]").disabled = count === 0;
    };

    // Kedaluwarsa = tgl beli + umur simpan kategori, sampai user mengubah tanggalnya sendiri.
    const updateExpiry = (item) => {
        const expiry = item.querySelector("[data-receipt-expiry]");
        if (!expiry || expiry.dataset.touched) return;

        const purchased = item.querySelector("[data-receipt-purchased]")?.value;
        const start = purchased ? new Date(`${purchased}T00:00:00`) : new Date();
        if (Number.isNaN(start.getTime())) return;

        const category = item.querySelector("[data-receipt-category]")?.value;
        start.setDate(start.getDate() + Number(shelfDays[category] ?? 7));
        const pad = (n) => String(n).padStart(2, "0");
        expiry.value = `${start.getFullYear()}-${pad(start.getMonth() + 1)}-${pad(start.getDate())}`;
    };

    // Berat total mengikuti jumlah, selalu dihitung dari hasil scan supaya pembulatan tidak menumpuk.
    // Jumlah kosong/0, atau satuan berganti dari/ke takaran (500 ml -> 1 botol): pakai berat hasil scan.
    const parseBase = (value) => {
        const n = parseFloat(String(value ?? "").replace(",", "."));
        return Number.isFinite(n) && n > 0 ? n : null;
    };

    const scaledWeight = (item, weight) => {
        const baseWeight = parseBase(weight.dataset.baseWeight);
        const baseQuantity = parseBase(weight.dataset.baseQuantity);
        if (baseWeight === null) return null;

        const baseUnit = weight.dataset.baseUnit;
        const quantity = toNumber(item.querySelector("[data-receipt-qty]"));
        const unit = item.querySelector("[data-receipt-unit]")?.value;
        const comparable = unit === baseUnit || !(measuredUnits.includes(unit) || measuredUnits.includes(baseUnit));
        const ratio = baseQuantity !== null ? quantity / baseQuantity : 0;

        return comparable && ratio > 0 && ratio !== 1 && Number.isFinite(ratio)
            ? Math.max(1, Math.round(baseWeight * ratio * 100) / 100)
            : baseWeight;
    };

    const updateWeight = (item) => {
        const weight = item.querySelector("[data-receipt-weight]");
        if (!weight || weight.dataset.touched) return;

        const scaled = scaledWeight(item, weight);
        if (scaled !== null) weight.value = scaled;
    };

    // Isian lama setelah validasi gagal: berat yang tidak sesuai hitungan berarti diisi atau dikosongkan user.
    for (const item of items) {
        const weight = item.querySelector("[data-receipt-weight]");
        const scaled = weight ? scaledWeight(item, weight) : null;
        if (scaled !== null && toNumber(weight) !== scaled) {
            weight.dataset.touched = "1";
        }
    }

    // Isian salah di "Detail info" yang tertutup: buka dulu, supaya browser bisa menampilkan pesannya.
    form.addEventListener("invalid", (event) => {
        const details = event.target.closest("details");
        if (details) details.open = true;
    }, true);

    form.addEventListener("input", (event) => {
        const item = event.target.closest("[data-receipt-item]");
        if (item && event.target.matches("[data-receipt-weight]")) {
            event.target.dataset.touched = "1";
        } else if (item && event.target.matches("[data-receipt-qty], [data-receipt-unit]")) {
            updateWeight(item);
        }
        refresh();
    });
    form.addEventListener("change", (event) => {
        const item = event.target.closest("[data-receipt-item]");
        if (item && event.target.matches("[data-receipt-expiry]")) {
            event.target.dataset.touched = "1";
        } else if (item && event.target.matches("[data-receipt-category], [data-receipt-purchased]")) {
            updateExpiry(item);
        } else if (item && event.target.matches("[data-receipt-unit]")) {
            updateWeight(item);
        }
        refresh();
    });

    refresh();
}

initReceiptReview();
