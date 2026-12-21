<?php
// teste_upload.php — página TEMPORÁRIA de diagnóstico. Apagar depois dos testes.
include "verifica_login.php";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $f = $_FILES['arquivo'] ?? null;
    echo json_encode([
        'content_length'      => (int)($_SERVER['CONTENT_LENGTH'] ?? 0),
        'ficheiro_bytes'      => $f['size'] ?? null,
        'ficheiro_erro_php'   => $f['error'] ?? null,
        'upload_max_filesize' => ini_get('upload_max_filesize'),
        'post_max_size'       => ini_get('post_max_size'),
        'servidor'            => $_SERVER['SERVER_SOFTWARE'] ?? '?',
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Teste de upload</title>
<style>
body{font-family:sans-serif;padding:14px;background:#fff;color:#111}
button{display:block;width:100%;margin:8px 0;padding:14px;font-size:1rem;border:0;border-radius:8px;background:#2563eb;color:#fff}
pre{white-space:pre-wrap;word-break:break-word;background:#f3f4f6;padding:10px;border-radius:8px;font-size:.8rem}
</style>
</head>
<body>
<h3>Diagnóstico de upload</h3>
<p>Corre os testes por ordem e copia o resultado todo.</p>

<button onclick="testeGerado(100*1024)">1. Enviar 100 KB gerados</button>
<button onclick="testeGerado(2.5*1024*1024)">2. Enviar 2,5 MB gerados</button>
<button onclick="testeGerado(10*1024*1024)">3. Enviar 10 MB gerados</button>

<input type="file" id="f" accept="video/*,image/*" style="margin:10px 0;width:100%">
<button onclick="testeFicheiro(false)">4. Enviar ficheiro escolhido (original)</button>
<button onclick="testeFicheiro(true)">5. Enviar ficheiro escolhido (cópia em memória)</button>

<pre id="out">Aguardando…</pre>

<script>
const out = document.getElementById('out');
const log = t => { out.textContent += '\n' + t; };
out.textContent = 'Pronto. ' + navigator.userAgent;

function enviar(blob, nome) {
    return new Promise(resolve => {
        const fd = new FormData();
        fd.append('arquivo', blob, nome);
        const xhr = new XMLHttpRequest();
        const t0 = Date.now();
        let ultimo = 0;
        xhr.upload.onprogress = e => { ultimo = e.loaded; };
        xhr.onload = () => resolve(`OK HTTP ${xhr.status} em ${(Date.now()-t0)/1000}s → ${xhr.responseText.substring(0,300)}`);
        xhr.onerror = () => resolve(`FALHOU readyState=${xhr.readyState} status=${xhr.status} em ${(Date.now()-t0)/1000}s, enviados antes do erro: ${ultimo} bytes`);
        xhr.ontimeout = () => resolve('TIMEOUT');
        xhr.timeout = 120000;
        xhr.open('POST', 'teste_upload.php', true);
        xhr.withCredentials = true;
        xhr.send(fd);
    });
}

function gerar(bytes) {
    const buf = new Uint8Array(bytes);
    const chunk = new Uint8Array(65536);
    crypto.getRandomValues(chunk);
    for (let i = 0; i < bytes; i += chunk.length) buf.set(chunk.subarray(0, Math.min(chunk.length, bytes - i)), i);
    return new Blob([buf], { type: 'application/octet-stream' });
}

async function testeGerado(bytes) {
    log(`\n[gerado ${(bytes/1048576).toFixed(2)} MB] a enviar…`);
    log(await enviar(gerar(bytes), 'teste.bin'));
}

async function testeFicheiro(copiar) {
    const file = document.getElementById('f').files[0];
    if (!file) { log('Escolhe primeiro um ficheiro.'); return; }
    log(`\n[ficheiro ${copiar ? 'cópia em memória' : 'original'}] ${file.name}, ${file.size} bytes, tipo ${file.type}`);
    let blob = file;
    if (copiar) {
        try { blob = new Blob([await file.arrayBuffer()], { type: file.type }); }
        catch (e) { log('Não foi possível copiar para memória: ' + e.message); return; }
    }
    log(await enviar(blob, file.name));
}
</script>
</body>
</html>
