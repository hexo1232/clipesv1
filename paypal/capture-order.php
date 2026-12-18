<?php
// paypal/capture-order.php
session_start();
include "../conexao.php";

// ── Helper cURL com timeouts ────────────────────────────────────────────────
function paypal_http(string $method, string $url, array $headers, ?string $body = null, ?string $userpwd = null): array
{
    $ch = curl_init();
    $opts = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = $body ?? '';
    }
    if ($userpwd !== null) {
        $opts[CURLOPT_USERPWD] = $userpwd;
    }
    curl_setopt_array($ch, $opts);
    $raw  = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        error_log("PAYPAL cURL erro ($url): $err");
        return ['http' => 0, 'data' => []];
    }
    return ['http' => $http, 'data' => json_decode($raw, true) ?: []];
}

function voltar(string $motivo): void
{
    header('Location: /index.php?payment=' . $motivo);
    exit;
}

// ── 1. Token do PayPal (parâmetro ?token=ORDER_ID) ──────────────────────────
$order_id = $_GET['token'] ?? '';
if (!preg_match('/^[A-Za-z0-9_-]{5,64}$/', $order_id)) {
    voltar('error');
}

$client_id = getenv('PAYPAL_CLIENT_ID');
$secret    = getenv('PAYPAL_SECRET');
$base_url  = getenv('PAYPAL_BASE_URL') ?: 'https://api-m.paypal.com';

// ── 2. Access token ─────────────────────────────────────────────────────────
$auth = paypal_http(
    'POST', "$base_url/v1/oauth2/token",
    ['Accept: application/json'],
    'grant_type=client_credentials',
    "$client_id:$secret"
);
$access_token = $auth['data']['access_token'] ?? '';
if ($access_token === '') {
    error_log('PAYPAL: falha ao obter access token (HTTP ' . $auth['http'] . ')');
    voltar('error');
}
$bearer = ["Authorization: Bearer $access_token", 'Content-Type: application/json'];

// ── 3. Capturar (PayPal-Request-Id torna a chamada idempotente) ─────────────
$res     = paypal_http('POST', "$base_url/v2/checkout/orders/$order_id/capture",
                       array_merge($bearer, ["PayPal-Request-Id: capture-$order_id"]), '{}');
$capture = $res['data'];

// Página recarregada / captura repetida: buscar a ordem já capturada
$ja_capturada = false;
foreach (($capture['details'] ?? []) as $d) {
    if (($d['issue'] ?? '') === 'ORDER_ALREADY_CAPTURED') {
        $ja_capturada = true;
    }
}
if ($ja_capturada) {
    $res     = paypal_http('GET', "$base_url/v2/checkout/orders/$order_id", $bearer);
    $capture = $res['data'];
}

if (($capture['status'] ?? '') !== 'COMPLETED') {
    error_log("PAYPAL: ordem $order_id não concluída. HTTP {$res['http']} | " . json_encode($capture));
    voltar('failed');
}

// ── 4. Dados da transação ───────────────────────────────────────────────────
$unit           = $capture['purchase_units'][0] ?? [];
$capture_unit   = $unit['payments']['captures'][0] ?? [];
$transaction_id = $capture_unit['id'] ?? '';
$status_captura = $capture_unit['status'] ?? 'COMPLETED';   // COMPLETED ou PENDING
$amount_paid    = $capture_unit['amount']['value'] ?? null;
$currency       = $capture_unit['amount']['currency_code'] ?? 'USD';
$payer_email    = $capture['payer']['email_address'] ?? '';
$payer_name     = trim(($capture['payer']['name']['given_name'] ?? '') . ' ' . ($capture['payer']['name']['surname'] ?? ''));

// ── 5. Qual é o vídeo? Fonte principal: reference_id enviado ao PayPal ──────
$id_video = 0;
if (preg_match('/^video_(\d+)$/', $unit['reference_id'] ?? '', $m)) {
    $id_video = (int) $m[1];
}
$pending = $_SESSION['paypal_pending'] ?? [];
if ($id_video <= 0 && !empty($pending['id_video'])) {
    $id_video = (int) $pending['id_video'];   // fallback: sessão
}

$nome_video = $pending['nome_video'] ?? 'Unknown video';
$preco_bd   = null;
if ($id_video > 0) {
    try {
        $st = $conexao->prepare("SELECT nome_video, preco FROM video WHERE id_video = ?");
        $st->execute([$id_video]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $nome_video = $row['nome_video'];
            $preco_bd   = (float) $row['preco'];
        }
    } catch (Throwable $e) {
        error_log('PAYPAL: erro a ler vídeo: ' . $e->getMessage());
    }
}

// Aviso (não bloqueia, o dinheiro já foi cobrado) se o valor não bate com a BD
if ($preco_bd !== null && $amount_paid !== null && abs($preco_bd - (float) $amount_paid) > 0.009) {
    error_log("PAYPAL ALERTA: valor pago $amount_paid difere do preço $preco_bd (video $id_video, tx $transaction_id)");
}

unset($_SESSION['paypal_pending']);

// ── 6. Registar a compra (não duplica se a página for recarregada) ──────────
if ($transaction_id !== '') {
    try {
        $stmt = $conexao->prepare("
            INSERT INTO compras (id_video, transaction_id, payer_email, payer_name, amount, currency, status, data_compra)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ON CONFLICT (transaction_id) DO NOTHING
        ");
        $stmt->execute([
            $id_video > 0 ? $id_video : null,
            $transaction_id,
            $payer_email,
            $payer_name,
            $amount_paid,
            $currency,
            $status_captura,
        ]);
    } catch (Throwable $e) {
        // O pagamento já foi feito: guarda tudo no log para nunca se perder
        error_log('PAYPAL COMPRA NAO GRAVADA: ' . $e->getMessage() . ' | ' . json_encode([
            'id_video' => $id_video, 'tx' => $transaction_id, 'email' => $payer_email,
            'nome' => $payer_name, 'valor' => $amount_paid, 'moeda' => $currency, 'status' => $status_captura,
        ]));
    }
} else {
    error_log("PAYPAL: ordem $order_id COMPLETED mas sem transaction_id. Payload: " . json_encode($capture));
}

// ── 7. Pagamento ainda pendente no PayPal ───────────────────────────────────
if ($status_captura !== 'COMPLETED') {
    voltar('pending');
}

// ── 8. Redirecionar para o Telegram com os dados da compra ──────────────────
$telegram_base = rtrim(getenv('TELEGRAM_LINK') ?: 'https://t.me/xxxx', '/');
$mensagem = urlencode(
    "✅ Payment Confirmed!\n\n" .
    "🎬 Video: $nome_video\n" .
    "🆔 Video ID: $id_video\n" .
    "💰 Amount: $currency " . ($amount_paid ?? 'N/A') . "\n" .
    "🔖 Transaction ID: $transaction_id\n" .
    "👤 Buyer: $payer_name ($payer_email)\n\n" .
    "Please send me my video access. Thank you!"
);

header("Location: $telegram_base?text=$mensagem");
exit;
