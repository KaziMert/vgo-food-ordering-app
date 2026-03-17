<?php
// Tek tıkla tüm Türkiye seed + merchant/müşteri/kurye ve ürün/adres
// Not: "full" (resmi ilçeler) çok büyük olduğundan tek istekte timeout olabilir.
// Bu yüzden auto=1 ile batch/cursor üzerinden kademeli çalıştırma desteklenir.
// Kullanım:
// - Otomatik: seed_all_bootstrap.php?run=1&auto=1&min=2&products=3&addresses=1&mode=full&batch=25
// - Manuel:   seed_all_bootstrap.php?run=1&min=2&products=3&addresses=1&mode=metro

if (!isset($_GET['run']) || $_GET['run'] !== '1') {
    $base = isset($_SERVER['REQUEST_URI']) ? strtok($_SERVER['REQUEST_URI'], '?') : 'seed_all_bootstrap.php';
    echo "<div style=\"font-family:system-ui,Segoe UI,Arial;line-height:1.6\">";
    echo "<p><strong>Çalıştırmak için</strong> URL'ye <code>?run=1</code> ekleyin.<br>";
    echo "Opsiyonel parametreler: <code>min</code>, <code>products</code>, <code>addresses</code>, <code>mode</code> (metro|full), <code>auto</code>, <code>batch</code>.</p>";
    echo "<p>Hızlı başlatma:<br>";
    echo "<a href=\"" . htmlspecialchars($base) . "?run=1&auto=1&batch=25&min=2&products=3&addresses=1&mode=full\">Tam liste (81 il, resmi ilçeler) — otomatik (önerilen)</a><br>";
    echo "<a href=\"" . htmlspecialchars($base) . "?run=1&auto=1&batch=50&min=2&products=3&addresses=1&mode=metro\">Metro mod — otomatik</a><br>";
    echo "<a href=\"" . htmlspecialchars($base) . "?run=1&min=2&products=3&addresses=1&mode=metro\">Metro mod — tek sefer (manuel)</a></p>";
    echo "</div>";
    exit;
}

$min = isset($_GET['min']) ? (int)$_GET['min'] : 2;
$products = isset($_GET['products']) ? (int)$_GET['products'] : 3;
$addresses = isset($_GET['addresses']) ? (int)$_GET['addresses'] : 1;
$mode = isset($_GET['mode']) ? $_GET['mode'] : 'full';
$auto = isset($_GET['auto']) && $_GET['auto'] === '1';
$batch = isset($_GET['batch']) ? max(1, (int)$_GET['batch']) : 25;
$batch = min($batch, 200);

if ($auto) {
        header('Content-Type: text/html; charset=utf-8');
        $base = isset($_SERVER['REQUEST_URI']) ? strtok($_SERVER['REQUEST_URI'], '?') : 'seed_all_bootstrap.php';

        // Build URLs for the JS runner
        $zonesUrl = 'seed_tr_cities_zones.php?run=1&mode=' . rawurlencode($mode);
        $entitiesBase = 'seed_geo_entities.php?run=1'
                . '&min=' . rawurlencode((string)$min)
                . '&products=' . rawurlencode((string)$products)
                . '&addresses=' . rawurlencode((string)$addresses)
                . '&favorites=1&orders=1&items=2&debug=1'
                . '&batch=' . rawurlencode((string)$batch);

        echo "<div style=\"font-family:system-ui,Segoe UI,Arial;line-height:1.5;max-width:980px;margin:18px auto;padding:0 12px\">";
        echo "<h3>Seed Runner</h3>";
        echo "<p>Mode: <code>" . htmlspecialchars($mode) . "</code> | batch: <code>" . (int)$batch . "</code> | min/zone: <code>" . (int)$min . "</code></p>";
        echo "<p>Bu sayfa, timeout olmaması için seed işlemini parça parça çalıştırır. Sekmeyi kapatmayın.</p>";
        echo "<pre id=\"log\" style=\"white-space:pre-wrap;background:#111;color:#eee;padding:12px;border-radius:8px;max-height:70vh;overflow:auto\"></pre>";
        echo "<p><a href=\"" . htmlspecialchars($base) . "\">Geri</a></p>";
        echo "</div>";

                echo "<script>\n";
                echo "const ZONES_URL = " . json_encode($zonesUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ";\n";
                echo "const ENTITIES_BASE = " . json_encode($entitiesBase, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ";\n";
                echo <<<'JS'
const logEl = document.getElementById('log');
function log(msg){ logEl.textContent += msg + "\n"; logEl.scrollTop = logEl.scrollHeight; }

async function fetchText(url){
    const r = await fetch(url, {cache:'no-store'});
    return await r.text();
}

function parseProgress(text){
    // Looks for: PROGRESS cursor_in=0 cursor_out=123 batch=25 done=0
    const m = text.match(/PROGRESS\s+cursor_in=(\d+)\s+cursor_out=(\d+)\s+batch=(\d+)\s+done=(\d+)/);
    if (!m) return null;
    return {cursorIn: Number(m[1]), cursorOut: Number(m[2]), batch: Number(m[3]), done: m[4] === '1'};
}

(async function run(){
    log('--- Zones Seed ---');
    try {
        const z = await fetchText(ZONES_URL);
        log(z.trim());
    } catch (e) {
        log('Zones seed failed: ' + (e && e.message ? e.message : String(e)));
        return;
    }

    log('\n--- Entities Seed (batched) ---');
    let cursor = 0;
    let safety = 50000; // avoid infinite loops
    while (safety-- > 0) {
        const url = ENTITIES_BASE + '&cursor=' + encodeURIComponent(String(cursor));
        log('\n[request] cursor=' + cursor);
        let out = '';
        try {
            out = await fetchText(url);
        } catch (e) {
            log('Entities seed failed: ' + (e && e.message ? e.message : String(e)));
            return;
        }
        log(out.trim());
        const p = parseProgress(out);
        if (!p) {
            log('Could not parse PROGRESS line. Stopping.');
            return;
        }
        cursor = p.cursorOut;
        if (p.done) {
            log('\nDONE.');
            return;
        }
        if (p.cursorOut === 0) {
            log('Cursor did not advance. Stopping.');
            return;
        }
    }
    log('Safety stop reached.');
})();
JS;
                echo "</script>";

        exit;
}

function passthru_script(string $path, array $query = []): array {
    $_GET = $query; // crude but effective for same-process include
    ob_start();
    include $path;
    $out = ob_get_clean();
    return [200, $out];
}

// 1) Zones seed (81 il)
list($code1, $out1) = passthru_script(__DIR__ . '/seed_tr_cities_zones.php', ['run' => '1', 'mode' => $mode]);
// 2) Entities seed (merchant/müşteri/kurye + ürün/adres)
list($code2, $out2) = passthru_script(__DIR__ . '/seed_geo_entities.php', [
    'run' => '1',
    'min' => (string)$min,
    'products' => (string)$products,
    'addresses' => (string)$addresses,
    'favorites' => '1',
    'orders' => '1',
    'items' => '2',
    'debug' => '1',
]);

header('Content-Type: text/plain; charset=utf-8');

echo "--- Zones Seed ---\n";
echo $out1 . "\n\n";

echo "--- Entities Seed ---\n";
echo $out2 . "\n";
