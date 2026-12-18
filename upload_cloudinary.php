<?php
// ════════════════════════════════════════════════════════════════════════════
//  upload_cloudinary.php
//  - ?ping=1  : teste rápido (servidor vivo + sessão válida), devolve JSON
//  - POST     : encripta o ficheiro e envia o blob cifrado para a Cloudinary
//  Responde SEMPRE em JSON (nunca faz redirect), para o XHR conseguir ler o erro.
// ════════════════════════════════════════════════════════════════════════════

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function responder(array $dados, int $http = 200): void
{
    http_response_code($http);
    echo json_encode($dados);
    exit;
}

// Converte erros fatais/avisos em JSON em vez de página HTML ou ligação cortada
ini_set('display_errors', '0');
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('FATAL upload_cloudinary: ' . $e['message'] . ' em ' . $e['file'] . ':' . $e['line']);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['erro' => 'Erro fatal no servidor: ' . $e['message']]);
    }
});

@set_time_limit(300);
@ini_set('memory_limit', '256M');

// ── Sessão (sem redirect: devolve 401 em JSON) ──────────────────────────────
if (!isset($_SESSION['usuario'])) {
    responder(['erro' => 'Sessão expirada. Faça login novamente.', 'sessao_expirada' => true], 401);
}

// ── Ping de diagnóstico ─────────────────────────────────────────────────────
if (isset($_GET['ping'])) {
    responder([
        'ok'                  => true,
        'upload_max_filesize' => ini_get('upload_max_filesize'),
        'post_max_size'       => ini_get('post_max_size'),
        'tem_master_key'      => (bool) getenv('CRYPTO_MASTER_KEY'),
        'tem_cloudinary_env'  => (bool) (getenv('CLOUDINARY_CLOUD_NAME') && getenv('CLOUDINARY_API_KEY') && getenv('CLOUDINARY_API_SECRET')),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(['erro' => 'Método não permitido.'], 405);
}

// ── post_max_size excedido: o PHP descarta $_FILES e $_POST em silêncio ─────
if (empty($_FILES) && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    responder([
        'erro' => 'O ficheiro excede o limite do servidor (post_max_size=' . ini_get('post_max_size')
                . ', upload_max_filesize=' . ini_get('upload_max_filesize') . ').',
    ], 413);
}

if (!isset($_FILES['arquivo'])) {
    responder(['erro' => 'Nenhum ficheiro recebido.'], 400);
}

if ($_FILES['arquivo']['error'] !== UPLOAD_ERR_OK) {
    $mapa = [
        UPLOAD_ERR_INI_SIZE   => 'O ficheiro excede upload_max_filesize (' . ini_get('upload_max_filesize') . ').',
        UPLOAD_ERR_FORM_SIZE  => 'O ficheiro excede o tamanho máximo do formulário.',
        UPLOAD_ERR_PARTIAL    => 'O ficheiro foi enviado só parcialmente. Tente novamente.',
        UPLOAD_ERR_NO_FILE    => 'Nenhum ficheiro foi enviado.',
        UPLOAD_ERR_NO_TMP_DIR => 'Servidor sem pasta temporária.',
        UPLOAD_ERR_CANT_WRITE => 'Servidor sem espaço/permissão para gravar o ficheiro.',
        UPLOAD_ERR_EXTENSION  => 'Uma extensão PHP bloqueou o upload.',
    ];
    $cod = $_FILES['arquivo']['error'];
    responder(['erro' => $mapa[$cod] ?? ('Erro de upload (código ' . $cod . ').')], 400);
}

$tipo = $_POST['tipo'] ?? '';
if (!in_array($tipo, ['video', 'imagem'], true)) {
    responder(['erro' => 'Tipo de ficheiro inválido.'], 400);
}

// ── Validações de tamanho / mime ────────────────────────────────────────────
$tamanhoMax = $tipo === 'video' ? 100 * 1024 * 1024 : 5 * 1024 * 1024;
if ($_FILES['arquivo']['size'] > $tamanhoMax) {
    responder(['erro' => 'Ficheiro excede o tamanho máximo permitido.'], 400);
}

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime  = finfo_file($finfo, $_FILES['arquivo']['tmp_name']);
finfo_close($finfo);

$mimesPermitidos = $tipo === 'video'
    ? ['video/mp4', 'video/webm', 'video/ogg']
    : ['image/jpeg', 'image/png', 'image/webp'];

if (!in_array($mime, $mimesPermitidos, true)) {
    responder(['erro' => 'Formato de ficheiro não suportado (' . $mime . ').'], 400);
}

$tmpOriginal = $_FILES['arquivo']['tmp_name'];
$tmpCifrado  = tempnam(sys_get_temp_dir(), 'enc_');
// exit() dentro do try não executa o finally, por isso a limpeza fica no shutdown
register_shutdown_function(function () use ($tmpCifrado) {
    if ($tmpCifrado && file_exists($tmpCifrado)) {
        @unlink($tmpCifrado);
    }
});

try {
    require_once __DIR__ . '/crypto_helper.php';
    $cloudinary = require __DIR__ . '/cloudinary_config.php';

    // 1. Material criptográfico único
    $material = CryptoHelper::gerarMaterialParaNovoFicheiro();

    // 2. Encriptar para temporário local
    CryptoHelper::encriptarFicheiro($tmpOriginal, $tmpCifrado, $material['file_key_raw'], $material['iv_hex']);

    // 3. public_id aleatório
    $publicId = ($tipo === 'video' ? 'vp_' : 'ip_') . bin2hex(random_bytes(16));

    // 4. Upload do blob cifrado (raw)
    $resultado = $cloudinary->uploadApi()->upload($tmpCifrado, [
        'resource_type'   => 'raw',
        'public_id'       => $publicId,
        'folder'          => 'encrypted_media',
        'overwrite'       => false,
        'use_filename'    => false,
        'unique_filename' => false,
    ]);

    if (empty($resultado['public_id'])) {
        throw new RuntimeException('Cloudinary não devolveu public_id.');
    }

    // 5. Resposta (a chave em claro NUNCA é enviada)
    responder([
        'public_id' => $resultado['public_id'],
        'iv'        => $material['iv_hex'],
        'key_enc'   => $material['key_enc_b64'],
        'tipo'      => $tipo,
        'mime'      => $mime,
        'tamanho'   => filesize($tmpCifrado),
    ]);

} catch (Throwable $e) {
    error_log('ERRO UPLOAD ENCRIPTADO: ' . $e->getMessage());
    responder(['erro' => 'Falha ao processar o upload: ' . $e->getMessage()], 500);
} finally {
    if (isset($tmpCifrado) && file_exists($tmpCifrado)) {
        @unlink($tmpCifrado);
    }
}
