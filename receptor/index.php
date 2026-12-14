<?php
/**
 * caixa-preta: receptor. Fica em qualquer hospedagem com PHP FORA do servidor vigiado.
 *
 * Recebe a batida do coletor (POST k, boot, caixa), grava:
 *   - batida.json  { "t": quando chegou, "boot": epoch do boot da máquina }  → o vigia.php usa
 *   - caixa.log    uma linha por minuto, com rotação em ~4 MB (≈ 2 semanas)  → o leitor usa
 * Sem a chave certa responde 404, como se não existisse.
 *
 * Configuração: arquivo caixa-preta.env FORA da pasta pública (CAIXA_DADOS aponta pra ele),
 * com CAIXA_CHAVE=... e, opcionalmente, CAIXA_FUSO=America/Sao_Paulo.
 */
declare(strict_types=1);

$dados = getenv("CAIXA_DADOS") ?: dirname(__DIR__, 2) . "/caixa-preta-dados";
$cfg = [];
foreach (@file("$dados/caixa-preta.env", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
    if ($l[0] !== "#" && str_contains($l, "=")) { [$k, $v] = explode("=", $l, 2); $cfg[trim($k)] = trim($v); }
}
$chave = $cfg["CAIXA_CHAVE"] ?? "";

if ($_SERVER["REQUEST_METHOD"] !== "POST" || $chave === "" || !hash_equals($chave, (string) ($_POST["k"] ?? ""))) {
    http_response_code(404);
    exit;
}

$boot = (int) ($_POST["boot"] ?? 0);
file_put_contents("$dados/batida.json", json_encode(["t" => time(), "boot" => $boot]), LOCK_EX);

// Mesmo alfabeto que o coletor usa; corta em 500 caracteres pra ninguém encher o disco por aqui.
$caixa = substr(preg_replace('/[^A-Za-z0-9=.:_ \/-]/', '', (string) ($_POST["caixa"] ?? "")), 0, 500);
if ($caixa !== "") {
    $log = "$dados/caixa.log";
    if (@filesize($log) > 4_000_000) @rename($log, "$log.1");
    $quando = (new DateTime("now", new DateTimeZone($cfg["CAIXA_FUSO"] ?? "UTC")))->format("Y-m-d H:i:s");
    file_put_contents($log, "$quando boot=$boot $caixa\n", FILE_APPEND | LOCK_EX);
}
header("Cache-Control: no-store");
echo "ok";
