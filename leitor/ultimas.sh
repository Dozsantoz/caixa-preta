#!/bin/sh
# caixa-preta: leitor. Acha os buracos no log (minutos sem batida = a máquina caiu ou ficou sem rede) e mostra
# as últimas linhas antes de cada um, com um palpite do motivo pela última leitura:
#   CALOR       cpu >= LIMITE_CPU (padrão 90 °C) com a máquina leve
#   SOBRECARGA  psi >= 60, ou load >= 2× núcleos, ou swap subindo rápido
#   ENERGIA?    tudo normal até a última linha e reiniciou: queda de energia ou travamento de hardware
#   REDE        não reiniciou: a máquina ficou ligada, só não conseguiu mandar
#
#   sh ultimas.sh caixa.log [linhas antes] [quantas quedas]       (padrão: 8 linhas, 3 quedas mais recentes)
set -eu
LOG=${1:?uso: ultimas.sh caixa.log [linhas] [quedas]}
N=${2:-8}
QUEDAS=${3:-3}
NUCLEOS=${NUCLEOS:-$(nproc 2>/dev/null || echo 4)}
LIMITE_CPU=${LIMITE_CPU:-90}

cat "$LOG.1" "$LOG" 2>/dev/null | awk -v N="$N" -v Q="$QUEDAS" -v NUC="$NUCLEOS" -v LCPU="$LIMITE_CPU" '
function epoch(d, t,   s) { s = d " " t; gsub(/[-:]/, " ", s); return mktime(s) }
function campo(l, k,   m) { if (match(l, " " k "=[^ ]*")) { m = substr(l, RSTART + length(k) + 2, RLENGTH - length(k) - 2); return m } return "" }
function palpite(l, reiniciou,   cpu, psi, load, swap) {
    cpu = campo(l, "cpu") + 0; psi = campo(l, "psi") + 0; load = campo(l, "load") + 0
    if (cpu >= LCPU && load < NUC) return "CALOR (cpu " cpu " °C com load " load ")"
    if (psi >= 60 || load >= 2 * NUC) return "SOBRECARGA (load " load ", psi " psi "%, top " campo(l, "top") ")"
    if (!reiniciou) return "REDE (não reiniciou)"
    return "ENERGIA ou travamento de hardware (tudo normal até o fim)"
}
{
    t = epoch($1, $2); b = campo($0, "boot")
    if (prev_t && t - prev_t > 150) {
        q++; buraco[q] = t - prev_t; ini[q] = prev_data; rein[q] = (b != prev_b)
        ult[q] = linhas[(n - 1) % N]; corpo[q] = ""
        for (i = (n > N ? n - N : 0); i < n; i++) corpo[q] = corpo[q] "  " linhas[i % N] "\n"
    }
    linhas[n % N] = $0; n++; prev_t = t; prev_b = b; prev_data = $1 " " $2
}
END {
    if (!q) { print "Nenhuma queda no log (" n " linhas)."; exit }
    for (k = (q > Q ? q - Q + 1 : 1); k <= q; k++) {
        printf "== Queda %d: última batida %s, %d min sem sinal, %s\n", k, ini[k], buraco[k] / 60, rein[k] ? "REINICIOU" : "não reiniciou"
        printf "%s", corpo[k]
        printf "   palpite: %s\n\n", palpite(ult[k], rein[k])
    }
}'
