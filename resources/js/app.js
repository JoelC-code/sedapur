import "./bootstrap";
import "./modules/dialogs";
import "./receipt-review";
import "./modules/scan-upload";
import "./modules/invitation";
import "./modules/form-handling";
import "./modules/expiry-date";
import "./modules/dynamic-ui";

// supabase-js hanya dimuat di halaman daftar belanja.
if (document.querySelector("[data-realtime-table]")) import("./realtime-list");

// Daftarkan service worker untuk instalasi PWA, cache aset build, dan halaman offline.
if ("serviceWorker" in navigator) {
    window.addEventListener("load", () => {
        navigator.serviceWorker.register("/sw.js").catch(() => {
             
        });
    });
}