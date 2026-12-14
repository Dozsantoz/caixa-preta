# caixa-preta

**A caixa-preta do seu servidor Linux.** A cada minuto o servidor mede temperatura, carga, pressão de CPU, memória,
swap, energia e o processo que mais pesa, e manda tudo **pra fora da máquina**. Quando ele cai seco, a última linha
gravada mostra o que estava acontecendo no minuto da queda. Um vigia do lado de fora avisa no Telegram em 2 a 3
minutos e, quando o servidor volta, diz se ele **reiniciou** (energia ou travamento) ou se só perdeu a rede.

Feito pra resolver um problema real (ver [Caso real](#caso-real)): um servidor de produção que caía sem deixar log.

```
== Queda 1: última batida 2026-11-04 23:16:02, 21 min sem sinal, REINICIOU
  23:13:02 cpu=78 fan=4400 load=4.4  psi=12 mem=6400 swap=3100 top=whisper-cli:290
  23:14:02 cpu=82 fan=4900 load=9.8  psi=41 mem=3100 swap=4200 top=whisper-cli:310
  23:15:02 cpu=80 fan=4900 load=21.5 psi=78 mem=900  swap=6100 top=whisper-cli:305
  23:16:02 cpu=76 fan=4900 load=35.2 psi=90 mem=210  swap=7800 top=whisper-cli:296
   palpite: SOBRECARGA (load 35.2, psi 90%, top whisper-cli:296)

== Queda 2: última batida 2026-11-05 13:50:40, 18 min sem sinal, REINICIOU
  13:47:40 cpu=93 fan=4325 load=1.4 psi=1 mem=6700 swap=3000 top=node:6
  13:48:40 cpu=97 fan=4325 load=1.1 psi=0 mem=6700 swap=3000 top=node:6
  13:49:40 cpu=91 fan=4325 load=1.3 psi=0 mem=6700 swap=3000 top=node:6
  13:50:40 cpu=90 fan=4325 load=1.2 psi=0 mem=6700 swap=3000 top=node:6
   palpite: CALOR (cpu 90 °C com load 1.2)
```
<sub>Saída do `leitor/ultimas.sh` sobre `exemplos/caixa.log`, um log ilustrativo montado com os números do caso real (colunas resumidas).</sub>

## O problema

Servidor caindo "seco": sem desligamento, sem kernel panic, sem OOM, o journal simplesmente termina no meio de
uma linha. Tudo o que o servidor sabia sobre a própria morte morreu junto com ele. Monitor comum (Uptime Kuma,
Prometheus no mesmo host) diz **que** caiu, não **por quê**. As causas candidatas pedem correções opostas:

| Causa | O que a última leitura mostra | Correção |
|---|---|---|
| Sobrecarga | load e PSI explodindo, RAM acabando, swap subindo | limitar processos (cgroups, fila) |
| Calor | CPU perto do crítico **com a máquina leve**, ventoinha no máximo | limpeza, pasta térmica, fluxo de ar |
| Energia / hardware | tudo normal até a última linha, e reiniciou | fonte, bateria, cabo, disco |
| Rede | não reiniciou, só parou de mandar | túnel, roteador, DNS |

Sem medir, qualquer conserto é chute. A caixa-preta transforma a queda em dado.

## Como funciona

```
 servidor vigiado                                    hospedagem externa (qualquer PHP)
 ┌──────────────────────────────┐   HTTPS POST       ┌───────────────────────────────────┐
 │ systemd timer (1 min)        │  k, boot, caixa    │ receptor/index.php                 │
 │ coletor/caixa-preta.sh ──────┼───────────────────▶│  ├─ batida.json  (última + boot)   │
 │  /sys/class/hwmon, thermal   │                    │  └─ caixa.log    (1 linha/min)     │
 │  /proc/pressure/cpu (PSI)    │                    │ receptor/vigia.php (cron 5 min)    │
 │  /proc/meminfo, loadavg, top │                    │  ├─ batida parada → 🔴 Telegram     │
 │  power_supply (AC, bateria)  │                    │  ├─ batida viva, serviço fora → 🟠  │
 │  + cópia no journal          │                    │  └─ voltou → 🟢 + reiniciou?        │
 └──────────────────────────────┘                    └───────────────────────────────────┘
```

- **Coletor** (`coletor/caixa-preta.sh`): POSIX sh, sem dependência além de `curl`, `awk` e `top`. Acha sozinho os
  sensores de Intel (`x86_pkg_temp`, `coretemp`), AMD (`k10temp`), NVMe, ventoinha e qualquer fonte de energia;
  nomes diferentes se ajustam por variável. Roda com `Nice=10` e IO `idle`: a medição não pode virar a carga que
  ela mede. O `top` é lido em duas amostras porque a primeira mede desde o boot, não o agora.
- **Receptor** (`receptor/index.php`): um arquivo. Sem a chave certa responde 404, como se não existisse. Saneia a
  linha (alfabeto fixo, 500 caracteres) e roda o log em ~4 MB (≈ 2 semanas).
- **Vigia** (`receptor/vigia.php`): o *dead man's switch*. Cron de 5 min com rodadas de 60 s por dentro, então o
  alerta sai em 2 a 3 min mesmo em hospedagem compartilhada. Confere um endereço de controle antes de acusar
  queda (se quem está sem internet é a própria hospedagem, a rodada não conta). Separa "desligou/travou" de
  "ligado, mas os serviços não respondem", porque a ação é outra. Na volta, o `boot` da batida diz se reiniciou.
- **Leitor** (`leitor/ultimas.sh`): acha os buracos no log e mostra os minutos antes de cada queda, com um palpite
  do motivo.

## Instalação

**1. Do lado de fora** (qualquer hospedagem com PHP 8 e cron):

```sh
# pasta de dados FORA da pública
mkdir -p ~/caixa-preta-dados && cp .env.example ~/caixa-preta-dados/caixa-preta.env   # edite: CAIXA_CHAVE, TELEGRAM_*
cp receptor/index.php ~/public_html/caixa/index.php
# cron de 5 em 5 min:
php /caminho/receptor/vigia.php
php receptor/vigia.php teste      # confere se o Telegram chega
```

Se a pasta de dados não estiver dois níveis acima do `index.php`, defina `CAIXA_DADOS` no ambiente do PHP.

**2. No servidor vigiado** (como root):

```sh
sh coletor/instalar.sh            # 1ª vez cria /etc/caixa-preta.env: preencha CAIXA_URL e CAIXA_CHAVE
sh coletor/instalar.sh            # 2ª vez instala o timer e manda a primeira batida
/usr/local/sbin/caixa-preta.sh --imprimir   # só mostra a leitura, sem enviar
```

**3. Depois de uma queda:**

```sh
sh leitor/ultimas.sh ~/caixa-preta-dados/caixa.log 10   # 10 linhas antes de cada uma das últimas 3 quedas
php receptor/vigia.php status
```

O leitor usa `mktime` do awk (gawk, ou mawk ≥ 1.3.4).

## Caso real

Um servidor Linux de produção, notebook transformado em servidor, com dezenas de serviços 24/7: robôs de
mensagens em tempo real, Postgres e Redis em Docker, render de vídeo e transcrição.

**Sintoma.** 12 de 13 boots em cinco semanas terminaram sem desligamento, o SSD acumulava 137 desligamentos
inseguros e o journal parava no meio da linha. Nenhum OOM, nenhuma mensagem de kernel.

**Primeira queda com a caixa-preta ligada: sobrecarga.** A última linha mostrou load de 4 para 35 em 3 minutos,
swap em 7,8 GB e a transcrição (Whisper) no topo, disputando CPU com todo o resto. Correção sem desligar nenhum
serviço: trava global de um job pesado por vez com `nice`/`ionice`, limites de CPU, IO e memória por serviço com
cgroups (slices de lote e de prioridade), health checks de 5 s para 60 s e a transcrição levada para fora, com o
local como reserva.

**Queda seguinte: calor.** Máquina quase parada (load 1, PSI 0), mas CPU entre 79 e 97 °C e ventoinha no máximo,
com cerca de 2,5 h de throttling a cada 15 h. O palpite "CALOR" separou isso de sobrecarga na hora. Troca de pasta
térmica e limpeza do dissipador.

**Antes e depois, mesma carga:**

| | Antes | Depois |
|---|---|---|
| CPU com carga normal | 69–87 °C, ventoinha 4.300–4.900 RPM (máx.) | **50 °C**, 3.350 RPM |
| 8 núcleos a 100% por 90 s | throttling | **66–69 °C, zero throttling**, ventoinha nem subiu |

Ganho de cerca de 20 °C, e o servidor parou de cair.

## Estrutura

```
coletor/   caixa-preta.sh · caixa-preta.service · caixa-preta.timer · instalar.sh
receptor/  index.php (recebe) · vigia.php (alerta)
leitor/    ultimas.sh (o que aconteceu antes de cada queda)
exemplos/  caixa.log (ilustrativo: reproduz as duas quedas do caso real, uma por sobrecarga e uma por calor)
```

## Licença

MIT
