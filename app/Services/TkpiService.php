<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class TkpiService
{
    /**
     * Kata umum yang di TKPI punya banyak varian atau ejaan lain. Tanpa ini "telur" bisa jatuh ke telur penyu.
     * Nama tujuan mengikuti ejaan di database/data/tkpi.csv, termasuk salah ketiknya ("telur aayam").
     *
     * @var array<string, string>
     */
    private const COMMON_NAMES = [
        'telur' => 'telur ayam ras, segar',
        'telor' => 'telur ayam ras, segar',
        'telur ayam' => 'telur ayam ras, segar',
        'telor ayam' => 'telur ayam ras, segar',
        'telur ayam negeri' => 'telur ayam ras, segar',
        'kuning telur' => 'telur ayam ras, bagian kuning, segar',
        'putih telur' => 'telur aayam ras, bagian putih, segar',
        'telur bebek' => 'telur bebek tambak, segar',
        'susu' => 'susu sapi, segar',
        'susu uht' => 'susu sapi, segar',
        'susu cair' => 'susu sapi, segar',
        'susu murni' => 'susu sapi, segar',
        'susu full cream' => 'susu sapi, segar',
        'susu uht full cream' => 'susu sapi, segar',
        'yogurt' => 'yoghurt, segar',
        'yogurt plain' => 'yoghurt, segar',
        'keju cheddar' => 'keju',
        'keju parut' => 'keju',
        'krim' => 'kepala susu - krim, segar',
        'butter' => 'mentega',
        'ayam' => 'ayam, daging, segar',
        'daging ayam' => 'ayam, daging, segar',
        'dada ayam' => 'ayam, daging, segar',
        'ayam dada' => 'ayam, daging, segar',
        'paha ayam' => 'ayam, daging, segar',
        'ayam paha' => 'ayam, daging, segar',
        'sayap ayam' => 'ayam, daging, segar',
        'ayam potong' => 'ayam, daging, segar',
        'ayam fillet' => 'ayam, daging, segar',
        'fillet ayam' => 'ayam, daging, segar',
        'daging' => 'sapi, daging, lemak sedang, segar',
        'daging sapi' => 'sapi, daging, lemak sedang, segar',
        'sapi' => 'sapi, daging, lemak sedang, segar',
        'daging giling' => 'sapi, daging, lemak sedang, segar',
        'daging cincang' => 'sapi, daging, lemak sedang, segar',
        'daging sapi giling' => 'sapi, daging, lemak sedang, segar',
        'hati sapi' => 'sapi, liver, segar',
        'babat' => 'sapi, babat, segar',
        'sosis' => 'sapi, daging, sosis',
        'kornet' => 'sapi, daging, kornet',
        'abon' => 'sapi, abon',
        'dendeng' => 'sapi, daging, dendeng, mentah',
        'dendeng sapi' => 'sapi, daging, dendeng, mentah',
        'domba' => 'domba, daging, kurus, segar',
        'babi' => 'babi, daging, kurus, segar',
        'kembung' => 'ikan oci, kembung, segar',
        'mujair' => 'ikan mujahir, segar',
        'ikan mujair' => 'ikan mujahir, segar',
        'tuna' => 'ikan tongkol, segar',
        'teri' => 'ikan teri, kering, mentah',
        'ikan teri' => 'ikan teri, kering, mentah',
        'teri medan' => 'ikan teri nasi, kering, mentah',
        'sarden kaleng' => 'sardines dalam kaleng',
        'belut' => 'belut, segar',
        'tahu putih' => 'tahu, mentah',
        'tahu kuning' => 'tahu, mentah',
        'kacang tanah' => 'kacang tanah, kering',
        'kacang hijau' => 'kacang hijau, kering',
        'kacang polong' => 'kacang kapri, segar',
        'kacang mede' => 'kacang mete/biji jambu monyet, segar',
        'kacang mente' => 'kacang mete/biji jambu monyet, segar',
        'selai kacang' => 'keju kacang tanah',
        'bayem' => 'bayam, segar',
        'bayam hijau' => 'bayam, segar',
        'mentimun' => 'ketimun, segar',
        'timun' => 'ketimun, segar',
        'tomat' => 'tomat merah, segar',
        'kol' => 'kool merah,kool putih',
        'kubis' => 'kool merah,kool putih',
        'kol putih' => 'kool merah,kool putih',
        'kol ungu' => 'kool merah,kool putih',
        'daun kol' => 'kool merah,kool putih',
        'kembang kol' => 'kool kembang',
        'bunga kol' => 'kool kembang',
        'sawi hijau' => 'sawi, segar',
        'pakcoy' => 'sawi putih',
        'pokcoy' => 'sawi putih',
        'caisim' => 'caisin, segar',
        'daun seledri' => 'seledri, segar',
        'toge' => 'taoge, segar',
        'tauge' => 'taoge, segar',
        'kecambah' => 'taoge, segar',
        'terung' => 'terong, segar',
        'terong ungu' => 'terong, segar',
        'pare' => 'paria putih, segar',
        'oyong' => 'gambas',
        'pete' => 'petai, segar',
        'jagung' => 'jagung muda, kuning, mentah',
        'jagung muda' => 'jagung muda, kuning, mentah',
        'jagung manis' => 'jagung muda, kuning, mentah',
        'jagung kuning' => 'jagung muda, kuning, mentah',
        'baby corn' => 'jagung muda / semi, segar',
        'singkong' => 'ketela pohon/ singkong, segar',
        'ubi' => 'ubi jalar, kuning, segar',
        'ubi ungu' => 'ubi jalar tinta/ kemayung',
        'talas' => 'talas bogor, segar',
        'bengkoang' => 'bengkuang, segar',
        'cabai' => 'cabai merah, segar',
        'cabe' => 'cabai merah, segar',
        'cabe merah' => 'cabai merah, segar',
        'cabe keriting' => 'cabai merah, segar',
        'cabai keriting' => 'cabai merah, segar',
        'cabai merah keriting' => 'cabai merah, segar',
        'cabe merah keriting' => 'cabai merah, segar',
        'cabe rawit' => 'cabai rawit, segar',
        'cabai rawit merah' => 'cabai rawit, segar',
        'cabe rawit merah' => 'cabai rawit, segar',
        'cabe hijau' => 'cabai hijau, segar',
        'bawang' => 'bawang merah, segar',
        'bawang bombai' => 'bawang bombay, segar',
        'lengkuas' => 'boros laja',
        'laos' => 'boros laja',
        'lada' => 'merica, kering',
        'lada hitam' => 'merica, kering',
        'lada putih' => 'merica, kering',
        'asam jawa' => 'asam masak pohon, segar',
        'gula' => 'gula putih',
        'gula pasir' => 'gula putih',
        'gula merah' => 'gula aren',
        'gula jawa' => 'gula kelapa',
        'saus tomat' => 'saos tomat',
        'kecap asin' => 'kecap',
        'selai' => 'jam, selai',
        'coklat' => 'coklat manis, batang',
        'cokelat' => 'coklat manis, batang',
        'teh' => 'teh hitam daun kering',
        'teh celup' => 'teh hitam daun kering',
        'minyak' => 'minyak kelapa sawit',
        'minyak goreng' => 'minyak kelapa sawit',
        'santan kelapa' => 'santan murni',
        'santan kental' => 'santan murni',
        'santan instan' => 'santan murni',
        'kelapa parut' => 'kelapa tua, daging, segar',
        'kelapa muda' => 'kelapa muda, daging, segar',
        'jeruk' => 'jeruk manis, segar',
        'jeruk lemon' => 'lemon, segar',
        'jambu' => 'jambu biji',
        'nangka' => 'nangka masak pohon, segar',
        'sawo' => 'sawo manila, segar',
        'pisang cavendish' => 'pisang ambon, segar',
        'mangga harum manis' => 'mangga harumanis, segar',
        'alpokat' => 'alpukat, segar',
        'avokad' => 'alpukat, segar',
        'alpukat mentega' => 'alpukat, segar',
        'stroberi' => 'arbai, segar',
        'strawberry' => 'arbai, segar',
        'nasi putih' => 'nasi',
        'beras' => 'beras giling, mentah',
        'beras putih' => 'beras giling, mentah',
        'mie basah' => 'mi basah',
        'mie kering' => 'mi kering',
        'roti tawar' => 'roti putih',
        'roti gandum' => 'roti warna sawo matang',
        'tepung' => 'tepung terigu',
        'terigu' => 'tepung terigu',
        'tapioka' => 'tepung singkong/ tapioka',
        'tepung kanji' => 'tepung singkong/ tapioka',
        'tape' => 'tapai singkong',
        'tapai' => 'tapai singkong',
        'tape singkong' => 'tapai singkong',
    ];

    /** Kata yang terlalu umum, atau di TKPI hanya ada jenis/olahan lain. Lebih baik kosong daripada salah. */
    private const NO_MATCH = ['ikan', 'buah', 'sayur', 'daun', 'kacang', 'kue', 'bubur', 'mi', 'mie', 'anggur', 'gurame', 'lidah', 'es', 'asam', 'kulit', 'bunga', 'kembang', 'kepala', 'biji', 'akar'];

    /**
     * Cari nilai gizi per 100 g di tabel TKPI.
     *
     * Urutan prioritas: nama pokok yang sama persis, nama yang diawali teks pencarian,
     * bahan segar/mentah (isi kulkas), lalu nama terpendek (paling umum).
     *
     * @return array{name: string, calories: float, protein: float, carbohydrates: float, fat: float, bdd: float, metric_serving_amount: int, metric_serving_unit: string, data_source: string}|null
     */
    public function searchNutrition(string $ingredientName): ?array
    {
        $ingredientName = mb_substr(mb_scrub($ingredientName, 'UTF-8'), 0, 120);
        $item = null;

        foreach (array_diff($this->searchCandidates($ingredientName), self::NO_MATCH) as $search) {
            $item = $this->bestMatch(self::COMMON_NAMES[$search] ?? $search);

            if ($item) {
                break;
            }
        }

        if (! $item) {
            return null;
        }

        return [
            'name' => $item->nama_bahan,
            'calories' => (float) $item->kalori_100g,
            'protein' => (float) $item->protein_100g,
            'carbohydrates' => (float) $item->karbohidrat_100g,
            'fat' => (float) $item->lemak_100g,
            'bdd' => (float) $item->bdd,
            'metric_serving_amount' => 100,
            'metric_serving_unit' => 'g',
            'data_source' => 'tkpi',
        ];
    }

    private function searchCandidates(string $name): array
    {
        $withBracketText = $this->normalizeName(preg_replace('/[()\[\]]/u', ' ', $name) ?? $name);
        $withoutBracketText = $this->normalizeName(preg_replace('/\([^)]*\)?|\[[^\]]*\]?/u', ' ', $name) ?? $name);

        return array_values(array_unique(array_filter([$withBracketText, $withoutBracketText])));
    }

    private function normalizeName(string $name): string
    {
        // Keterangan belanja seperti "lokal" atau takaran seperti "250 g" tidak mengubah jenis bahan dan tidak ada di nama TKPI.
        $name = mb_strtolower($name);
        $name = preg_replace('/\b(?:segar|fresh|lokal|impor|import|organik)\b/u', ' ', $name) ?? $name;
        $name = preg_replace('/\b\d+(?:[.,]\d+)?\s*(?:kg|gr?|gram|ml|l|liter|butir|buah|ikat|bungkus|ekor|pcs)\b/iu', ' ', $name) ?? $name;
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

        return trim($name, ' -,.');
    }

    private function bestMatch(string $search): ?object
    {
        $like = DB::getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $escaped = addcslashes($search, '\\%_');
        $words = preg_split('/[\s,]+/u', $search, -1, PREG_SPLIT_NO_EMPTY);

        $query = DB::table('tkpi_items');

        // SQL hanya menyaring kasar; kecocokan kata utuh diputuskan di matchesWords() agar sama di semua database.
        foreach ($words as $word) {
            $query->whereRaw("nama_bahan {$like} ?", ['%'.addcslashes($word, '\\%_').'%']);
        }

        return $query
            ->orderByRaw(
                "case when nama_bahan {$like} ? or nama_bahan {$like} ? or nama_bahan {$like} ? then 0 when nama_bahan {$like} ? then 1 else 2 end",
                [$escaped, "{$escaped},%", "{$escaped} (%", "{$escaped}%"],
            )
            ->orderByRaw("case when nama_bahan {$like} '%segar%' or nama_bahan {$like} '%mentah%' then 0 else 1 end")
            ->orderByRaw('length(nama_bahan)')
            ->orderBy('id')
            ->get()
            ->first(fn (object $item): bool => $this->matchesWords($item->nama_bahan, $words));
    }

    /**
     * Kata utuh saja belum cukup: "Sereh" ada di "Pisang raja sereh". Nama bahan (setelah awalan "Ikan")
     * juga harus diawali kata pertama pencarian, atau dibalik dengan koma: "hati ayam" untuk "Ayam, hati".
     *
     * @param  list<string>  $words
     */
    private function matchesWords(string $foodName, array $words): bool
    {
        $patterns = array_map(fn (string $word): string => preg_quote($word, '/').'(?![\p{L}\p{N}])', $words);

        foreach ($patterns as $pattern) {
            if (! preg_match("/(?<![\p{L}\p{N}]){$pattern}/iu", $foodName)) {
                return false;
            }
        }

        $first = array_shift($patterns);
        $start = $patterns === [] ? $first : "(?:{$first}|(?:".implode('|', $patterns).").*,\s*{$first})";

        return (bool) preg_match("/^(?:ikan )?{$start}/iu", $foodName);
    }
}
