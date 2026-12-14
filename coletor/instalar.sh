#!/bin/sh
# Instala o coletor como timer do systemd. Rodar como root, de dentro da pasta coletor/.
set -eu
cd "$(dirname "$0")"
install -m 755 caixa-preta.sh /usr/local/sbin/caixa-preta.sh
install -m 644 caixa-preta.service caixa-preta.timer /etc/systemd/system/
if [ ! -e /etc/caixa-preta.env ]; then
    install -m 640 ../.env.example /etc/caixa-preta.env
    echo "Edite /etc/caixa-preta.env (CAIXA_URL e CAIXA_CHAVE) e rode este script de novo."
    exit 0
fi
echo "Leitura de agora:"; /usr/local/sbin/caixa-preta.sh --imprimir
systemctl daemon-reload
systemctl enable --now caixa-preta.timer
systemctl start caixa-preta.service && echo "Primeira batida enviada." || echo "Falhou: journalctl -u caixa-preta"
