<?php
/**
 * caixa-preta: vigia de fora ("dead man's switch"). Roda por cron na MESMA hospedagem do receptor.
 *
 * O servidor não consegue avisar que morreu: quem mandaria o alerta mora nele. Este script fica do lado de fora e:
 *   - a cada 60 s olha a idade da última batida e, se houver, bate nos endereços de saúde (em paralelo);
 *   - batida parada há mais de CAIXA_BATIDA_VIVA segundos, N rodadas seguidas ⇒ alerta no Telegram;
 *   - batida viva mas endereços fora ⇒ "máquina ligada, serviço/túnel com problema" (outro alerta, outra ação);
 *   - quando volta, compara o boot da batida: diz se a máquina REINICIOU (energia/travamento) ou só perdeu rede;
 *   - se a própria hospedagem estiver sem internet (controle falha), a rodada não conta.
 *
 * Cron de 5 em 5 min (o mais curto em muita hospedagem compartilhada): cada execução faz rodadas de 60 s
 * até perto de 5 min, então o alerta chega em 2 a 3 minutos.
 *
 *   php vigia.php          o que o cron roda
 *   php vigia.php status   estado atual, idade da batida e uma rodada de checagem
 *   php vigia.php teste    manda uma mensagem de teste pro Telegram
 *   php vigia.php leitura  últimas linhas da caixa antes da última queda (mesmo que leitor/ultimas.sh)
 *
 * Configuração em $CAIXA_DADOS/caixa-preta.env:
 *   TELEGRAM_TOKEN=...  TELEGRAM_CHAT=...  CAIXA_NOME=meu-servidor
 *   CAIXA_ALVOS="https://exemplo.com/healthz 200|https://outro.exemplo.com/ 401"   (opcional)
 *   CAIXA_BATIDA_VIVA=150  CAIXA_FALHAS=2  CAIXA_FUSO=America/Sao_Paulo
 */
declare(strict_types=1);
set_time_limit(0);

$DADOS = getenv("CAIXA_DADOS") ?: dirname(__DIR__, 2) . "/caixa-preta-dados";
$CFG = [];
foreach (@file("$DADOS/caixa-preta.env", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
    if ($l[0] !== "#" && str_contains($l, "=")) { [$k, $v] = explode("=", $l, 2); $CFG[trim($k)] = trim(trim($v), '"'); }
}
function cfg(string $k, string $padrao = ""): string { global $CFG; return $CFG[$k] ?? $padrao; }

date_default_timezone_set(cfg("CAIXA_FUSO", "UTC"));
const CONTROLE = "https://www.google.com/generate_204";   // prova de que a hospedagem tem internet
$NOME = cfg("CAIXA_NOME", "servidor");
$VIVA = (int) cfg("CAIXA_BATIDA_VIVA", "150");
$FALHAS = (int) cfg("CAIXA_FALHAS", "2");
$ESTADO = "$DADOS/vigia-estado.json";
$ALVOS = [];
foreach (array_filter(explode("|", cfg("CAIXA_ALVOS"))) as $a) {
    [$url, $http] = array_pad(preg_split('/\s+/', trim($a)), 2, "200");
    $ALVOS[] = [$url, (int) $http];
}

function hora(int $t): string { return $t ? date("H:i", $t) : "?"; }
function duracao(int $s): string {
    return $s < 3600 ? max(1, intdiv($s, 60)) . " min" : intdiv($s, 3600) . "h" . sprintf("%02d", intdiv($s % 3600, 60));
}
function batida(): array {
    global $DADOS;
    $b = @json_decode((string) @file_get_contents("$DADOS/batida.json"), true);
    return is_array($b) ? $b + ["t" => 0, "boot" => 0] : ["t" => 0, "boot" => 0];
}
function registra(string $msg): void {
    global $DADOS;
    @file_put_contents("$DADOS/vigia.log", date("Y-m-d H:i:s") . " $msg\n", FILE_APPEND | LOCK_EX);
}

function telegram(string $texto): bool {
    $token = cfg("TELEGRAM_TOKEN"); $chat = cfg("TELEGRAM_CHAT");
    if ($token === "" || $chat === "") return false;
    for ($i = 0; $i < 2; $i++) {
        $ch = curl_init("https://api.telegram.org/bot$token/sendMessage");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_POSTFIELDS => ["chat_id" => $chat, "text" => $texto, "disable_web_page_preview" => "true"]]);
        $r = json_decode((string) curl_exec($ch), true);
        curl_close($ch);
        if (($r["ok"] ?? false) === true) return true;
        sleep(3);
    }
    registra("telegram falhou");
    return false;
}

/** Bate em todos os alvos e no controle ao mesmo tempo. Devolve [algum alvo ok (ou null sem alvos), controle ok, resumo]. */
function rodada(array $alvos): array {
    $mh = curl_multi_init();
    $hs = [];
    foreach (array_merge($alvos, [[CONTROLE, 204]]) as $a) {
        $ch = curl_init($a[0]);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT => "caixa-preta-vigia/1.0"]);
        curl_multi_add_handle($mh, $ch);
        $hs[] = [$ch, $a];
    }
    do { curl_multi_exec($mh, $rodando); curl_multi_select($mh, 1.0); } while ($rodando > 0);
    $vivo = $alvos ? false : null; $controle = false; $resumo = [];
    foreach ($hs as [$ch, $a]) {
        $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === $a[1];
        curl_multi_remove_handle($mh, $ch);
        if ($a[0] === CONTROLE) { $controle = $ok; continue; }
        $vivo = $vivo || $ok;
        $resumo[] = parse_url($a[0], PHP_URL_HOST) . "=" . ($ok ? "ok" : "falhou");
    }
    curl_multi_close($mh);
    return [$vivo, $controle, implode(" · ", $resumo)];
}

function ciclo(): void {
    global $ALVOS, $ESTADO, $VIVA, $FALHAS, $NOME;
    $e = (@json_decode((string) @file_get_contents($ESTADO), true) ?: []) + ["status" => "up", "falhas" => 0, "desde" => 0, "boot" => 0];
    $b = batida();
    $batidaViva = $b["t"] > 0 && time() - $b["t"] <= $VIVA;
    [$alvosOk, $controle, $resumo] = rodada($ALVOS);
    $saudavel = $batidaViva && $alvosOk !== false;

    if (!$saudavel && !$controle) { registra("sem internet aqui, rodada ignorada"); return; }

    if ($saudavel) {
        if ($e["status"] === "down") {
            $txt = "🟢 $NOME voltou às " . hora(time()) . ", ficou " . duracao(time() - $e["desde"]) . " fora.";
            if ($e["boot"] && $b["boot"]) {
                $txt .= abs($b["boot"] - $e["boot"]) > 5
                    ? "\nREINICIOU (ligou às " . hora($b["boot"]) . "): energia ou travamento. Veja a caixa: php vigia.php leitura"
                    : "\nNão reiniciou: foi rede ou túnel.";
            }
            telegram($txt);
            registra("voltou");
        }
        file_put_contents($ESTADO, json_encode(["status" => "up", "falhas" => 0, "desde" => 0, "boot" => 0]), LOCK_EX);
        return;
    }

    $e["falhas"]++;
    if ($e["falhas"] === 1) { $e["desde"] = time(); $e["boot"] = $b["boot"]; }
    registra("falha {$e['falhas']} (batida " . ($batidaViva ? "viva" : "parada") . ") $resumo");
    if ($e["status"] !== "down" && $e["falhas"] >= $FALHAS) {
        $txt = $batidaViva
            ? "🟠 $NOME ligado, mas os serviços não respondem (desde " . hora($e["desde"]) . ").\n$resumo"
            : "🔴 $NOME FORA DO AR desde " . hora($e["desde"]) . ". Última batida às " . hora($b["t"]) .
              ": desligou, travou ou perdeu a internet.";
        telegram($txt . "\n\nAviso de novo quando voltar.");
        $e["status"] = "down";
        registra("ALERTA");
    }
    file_put_contents($ESTADO, json_encode($e), LOCK_EX);
}

$modo = $argv[1] ?? "";
if ($modo === "teste") { echo telegram("🧪 Teste do vigia da caixa-preta ($NOME).") ? "ok\n" : "falhou\n"; exit; }
if ($modo === "status") {
    $b = batida();
    echo "batida: " . ($b["t"] ? "há " . (time() - $b["t"]) . " s, boot " . date("d/m H:i", $b["boot"]) : "nenhuma") . "\n";
    echo "estado: " . (string) @file_get_contents($ESTADO) . "\n";
    [$ok, $controle, $resumo] = rodada($ALVOS);
    echo "alvos:  " . ($resumo ?: "nenhum configurado") . " · controle " . ($controle ? "ok" : "falhou") . "\n";
    exit;
}
if ($modo === "leitura") { passthru("sh " . escapeshellarg(dirname(__DIR__) . "/leitor/ultimas.sh") . " " . escapeshellarg("$DADOS/caixa.log")); exit; }

$lock = fopen("$DADOS/vigia.lock", "c");
if (!flock($lock, LOCK_EX | LOCK_NB)) exit;   // a execução anterior ainda está rodando
$inicio = time();
do {
    $t0 = time();
    ciclo();
    if ($t0 + 60 - $inicio > 270) break;
    sleep(max(1, $t0 + 60 - time()));
} while (true);
