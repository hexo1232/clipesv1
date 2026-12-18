<?php
// toggle_video_status.php  (versão PDO / PostgreSQL)
include "verifica_login.php";
include "conexao.php"; // PDO

if (!isset($_SESSION['usuario'])) {
    header("Location: login.php");
    exit;
}

$usuario   = $_SESSION['usuario'];
$id_perfil = $usuario['idperfil'] ?? null;

// Apenas Admin pode alterar status
if ($id_perfil != 1) {
    echo "<script>alert('Acesso negado!'); window.location.href='ver_videos.php';</script>";
    exit;
}

$id_video    = intval($_GET['id_video'] ?? 0);
$novo_status = intval($_GET['status'] ?? 1) === 1; // boolean

if ($id_video <= 0) {
    echo "<script>alert('Vídeo inválido!'); window.location.href='gerenciar_videos.php';</script>";
    exit;
}

try {
    $stmt = $conexao->prepare("UPDATE video SET ativo = :ativo WHERE id_video = :id");
    $stmt->bindValue(':ativo', $novo_status, PDO::PARAM_BOOL);
    $stmt->bindValue(':id',    $id_video,    PDO::PARAM_INT);
    $stmt->execute();

    if ($stmt->rowCount() > 0) {
        $status_texto = $novo_status ? "ativado" : "desativado";
        echo "<script>alert('✅ Vídeo $status_texto com sucesso!'); window.location.href='gerenciar_videos.php';</script>";
    } else {
        echo "<script>alert('⚠️ Nenhum vídeo foi alterado (já estava nesse estado ou não existe).'); window.location.href='gerenciar_videos.php';</script>";
    }
} catch (Throwable $e) {
    error_log('ERRO TOGGLE VIDEO: ' . $e->getMessage());
    echo "<script>alert('❌ Erro ao alterar status!'); window.location.href='gerenciar_videos.php';</script>";
}
// PDO não tem close(): a ligação fecha-se sozinha no fim do script.
