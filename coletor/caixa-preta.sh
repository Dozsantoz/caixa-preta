#!/bin/sh
# caixa-preta: coletor. Roda a cada minuto (systemd timer), mede o estado da máquina e manda pra FORA dela.
#
# Por que pra fora: quando um servidor cai "seco" (sem desligamento, log terminando no meio), o journal morre
# junto. A cópia que sobrevive é a que já saiu da máquina. Uma cópia local também vai pro journal (tag caixa-preta).
#
# Uma linha por minuto, chave=valor:
#   cpu/ssd/ssd2/pele  temperaturas em °C (x = sensor não existe nesta máquina)
#   fan   ventoinha em RPM          load  load average de 1 min       mhz  clock médio dos núcleos
#   psi   % do tempo com tarefa esperando CPU (/proc/pressure/cpu, avg10)
#   mem   RAM disponível em MB      swap  swap usado em MB
#   ac    1 = na tomada             bat   tensão da bateria em V
#   top   processo que mais usa CPU agora (nome:%)
#   boot  epoch do boot: o receptor usa pra saber se a máquina reiniciou entre duas batidas
#
# Configuração: /etc/caixa-preta.env (ver .env.example). Só CAIXA_URL e CAIXA_CHAVE são obrigatórios.
set -u
CONF=${CAIXA_CONF:-/etc/caixa-preta.env}
# shellcheck disable=SC1090
[ -r "$CONF" ] && . "$CONF"

# Sensores: cada máquina dá nome diferente. Os padrões cobrem Intel (x86_pkg_temp/coretemp), AMD (k10temp) e NVMe.
CPU_ZONA=${CAIXA_CPU_ZONA:-x86_pkg_temp}   # thermal_zone pelo "type"
CPU_HWMON=${CAIXA_CPU_HWMON:-coretemp k10temp zenpower}
SSD_HWMON=${CAIXA_SSD_HWMON:-nvme}
PELE_ZONA=${CAIXA_PELE_ZONA:-TSKN}         # temperatura de carcaça (notebooks); some se não existir
FAN_HWMON=${CAIXA_FAN_HWMON:-}             # vazio = primeiro hwmon que tiver fan1_input

hw() { # hw "<nomes>" <arquivo>: lê o arquivo do primeiro hwmon cujo "name" está na lista
    for h in /sys/class/hwmon/hwmon*; do
        n=$(cat "$h/name" 2>/dev/null)
        for quer in $1; do
            [ "$n" = "$quer" ] && [ -r "$h/$2" ] && { cat "$h/$2"; return; }
        done
    done
}
zona() { for z in /sys/class/thermal/thermal_zone*; do
    [ "$(cat "$z/type" 2>/dev/null)" = "$1" ] && { cat "$z/temp" 2>/dev/null; return; }; done; }
c() { [ -n "${1:-}" ] && echo $(($1 / 1000)) || echo x; }
fan() {
    if [ -n "$FAN_HWMON" ]; then hw "$FAN_HWMON" fan1_input; return; fi
    for f in /sys/class/hwmon/hwmon*/fan1_input; do [ -r "$f" ] && { cat "$f"; return; }; done
}
energia() { # ac e bat de qualquer fonte (AC, ADP1, ACAD / BAT0, BAT1)
    for p in /sys/class/power_supply/*; do
        case "$(cat "$p/type" 2>/dev/null)" in
            Mains)   AC=$(cat "$p/online" 2>/dev/null) ;;
            Battery) [ -r "$p/voltage_now" ] && [ "$(cat "$p/scope" 2>/dev/null)" != "Device" ] &&
                     BAT=$(awk '{printf "%.1f", $1/1e6}' "$p/voltage_now") ;;
        esac
    done
}

BOOT=$(awk '/^btime/{print $2}' /proc/stat)
CPU=$(zona "$CPU_ZONA"); [ -z "$CPU" ] && CPU=$(hw "$CPU_HWMON" temp1_input)
AC=""; BAT=""; energia
# top em duas amostras: a primeira do top -b mede desde o boot, a segunda é o "agora"
TOP=$(top -b -n 2 -d 0.5 -o %CPU -w 200 2>/dev/null |
      awk '/^top -/{n++} n==2 && $1 ~ /^[0-9]+$/ {print $12 ":" int($9); exit}')

LINHA="cpu=$(c "$CPU") ssd=$(c "$(hw "$SSD_HWMON" temp1_input)") ssd2=$(c "$(hw "$SSD_HWMON" temp3_input)")\
 pele=$(c "$(zona "$PELE_ZONA")") fan=$(fan) load=$(cut -d' ' -f1 /proc/loadavg)\
 mhz=$(awk '/cpu MHz/{s+=$4;n++} END{if(n) printf "%d", s/n}' /proc/cpuinfo)\
 psi=$(awk '/^some/{split($2,a,"="); printf "%d", a[2]}' /proc/pressure/cpu 2>/dev/null)\
 mem=$(awk '/MemAvailable/{printf "%d", $2/1024}' /proc/meminfo)\
 swap=$(awk '/SwapTotal/{t=$2} /SwapFree/{f=$2} END{printf "%d", (t-f)/1024}' /proc/meminfo)\
 ac=$AC bat=$BAT top=$TOP"
# o receptor só aceita esse alfabeto; limpar aqui evita linha cortada lá
LINHA=$(printf '%s' "$LINHA" | tr -cd 'A-Za-z0-9=.:_ /-')

if [ "${1:-}" = "--imprimir" ]; then echo "boot=$BOOT $LINHA"; exit 0; fi

logger -t caixa-preta "$LINHA" 2>/dev/null
: "${CAIXA_URL:?defina CAIXA_URL em $CONF}" "${CAIXA_CHAVE:?defina CAIXA_CHAVE em $CONF}"
# -4: em algumas redes o IPv6 de saída trava e a batida some sem motivo. Ajuste se a sua for só IPv6.
exec curl ${CAIXA_CURL_OPCOES:--4} -fsS -m 20 -o /dev/null \
    --data-urlencode "k=$CAIXA_CHAVE" -d "boot=$BOOT" --data-urlencode "caixa=$LINHA" "$CAIXA_URL"
