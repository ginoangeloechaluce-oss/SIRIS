#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

# Regenerate the SIRIS HTTPS server certificate for localhost and a LAN IP.
# The CA private key must remain outside the Git repository.

LAN_IP="${1:-}"

if [[ -z "$LAN_IP" ]]; then
    echo "Usage: $0 <Windows-LAN-IPv4>" >&2
    exit 1
fi

# Validate that the supplied address is a valid IPv4 address.
python3 - "$LAN_IP" <<'PY'
import ipaddress
import sys

try:
    address = ipaddress.ip_address(sys.argv[1])
    if address.version != 4:
        raise ValueError("IPv4 address required")
except ValueError as exc:
    print(f"Invalid LAN IPv4 address: {exc}", file=sys.stderr)
    sys.exit(1)
PY

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CERT_DIR="$REPO_ROOT/docker/nginx/certs"
CA_DIR="$HOME/.config/siris/tls"

CA_CERT="$CA_DIR/siris-ca.crt"
CA_KEY="$CA_DIR/siris-ca.key"
CA_SERIAL="$CA_DIR/siris-ca.srl"

SERVER_CERT="$CERT_DIR/siris-server.crt"
SERVER_KEY="$CERT_DIR/siris-server.key"

BACKUP_ROOT="$CA_DIR/server-backups"
TIMESTAMP="$(date +%Y%m%d-%H%M%S)"
WORK_DIR="$(mktemp -d "$CA_DIR/.siris-cert-renew.XXXXXX")"

cleanup() {
    rm -rf -- "$WORK_DIR"
}
trap cleanup EXIT

for file in "$CA_CERT" "$CA_KEY" "$CA_SERIAL" "$SERVER_CERT" "$SERVER_KEY"; do
    if [[ ! -f "$file" ]]; then
        echo "Required file is missing: $file" >&2
        exit 1
    fi
done

if [[ ! -d "$CERT_DIR" ]]; then
    echo "Certificate destination directory is missing: $CERT_DIR" >&2
    exit 1
fi

# Ensure the CA private key corresponds to the CA certificate.
CA_CERT_PUBLIC_KEY="$(
    openssl x509 -in "$CA_CERT" -pubkey -noout |
    openssl pkey -pubin -outform DER |
    sha256sum | awk '{print $1}'
)"

CA_KEY_PUBLIC_KEY="$(
    openssl pkey -in "$CA_KEY" -pubout -outform DER |
    sha256sum | awk '{print $1}'
)"

if [[ "$CA_CERT_PUBLIC_KEY" != "$CA_KEY_PUBLIC_KEY" ]]; then
    echo "CA certificate and private key do not match." >&2
    exit 1
fi

# Build a temporary server private key and certificate request.
openssl genpkey \
    -algorithm RSA \
    -pkeyopt rsa_keygen_bits:2048 \
    -out "$WORK_DIR/siris-server.key"

openssl req \
    -new \
    -key "$WORK_DIR/siris-server.key" \
    -out "$WORK_DIR/siris-server.csr" \
    -subj "/CN=$LAN_IP"

cat > "$WORK_DIR/siris-server.ext" <<EXT
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid,issuer
subjectAltName = @alt_names

[alt_names]
DNS.1 = localhost
IP.1 = 127.0.0.1
IP.2 = $LAN_IP
EXT

# Sign the new server certificate using the existing CA and serial file.
openssl x509 \
    -req \
    -in "$WORK_DIR/siris-server.csr" \
    -CA "$CA_CERT" \
    -CAkey "$CA_KEY" \
    -CAserial "$CA_SERIAL" \
    -days 365 \
    -sha256 \
    -extfile "$WORK_DIR/siris-server.ext" \
    -out "$WORK_DIR/siris-server.crt"

# Verify the certificate chain.
openssl verify -CAfile "$CA_CERT" "$WORK_DIR/siris-server.crt"

# Verify the certificate contains all required identities.
openssl x509 \
    -in "$WORK_DIR/siris-server.crt" \
    -noout -checkhost localhost

openssl x509 \
    -in "$WORK_DIR/siris-server.crt" \
    -noout -checkip 127.0.0.1

openssl x509 \
    -in "$WORK_DIR/siris-server.crt" \
    -noout -checkip "$LAN_IP"

# Verify the generated certificate and private key match.
CERT_PUBLIC_KEY="$(
    openssl x509 -in "$WORK_DIR/siris-server.crt" -pubkey -noout |
    openssl pkey -pubin -outform DER |
    sha256sum | awk '{print $1}'
)"

SERVER_KEY_PUBLIC_KEY="$(
    openssl pkey -in "$WORK_DIR/siris-server.key" -pubout -outform DER |
    sha256sum | awk '{print $1}'
)"

if [[ "$CERT_PUBLIC_KEY" != "$SERVER_KEY_PUBLIC_KEY" ]]; then
    echo "Generated server certificate and private key do not match." >&2
    exit 1
fi

# Preserve the current certificate and key outside the repository.
mkdir -p "$BACKUP_ROOT"
chmod 700 "$BACKUP_ROOT"

BACKUP_DIR="$BACKUP_ROOT/$TIMESTAMP"
mkdir "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

cp -p "$SERVER_CERT" "$BACKUP_DIR/siris-server.crt"
cp -p "$SERVER_KEY" "$BACKUP_DIR/siris-server.key"
chmod 600 "$BACKUP_DIR/siris-server.key"

# Stage replacement files on the same filesystem as the destination.
STAGED_CERT="$CERT_DIR/.siris-server.crt.new"
STAGED_KEY="$CERT_DIR/.siris-server.key.new"

cleanup_staged() {
    rm -f -- "$STAGED_CERT" "$STAGED_KEY"
}
trap 'cleanup_staged; cleanup' EXIT

install -m 644 "$WORK_DIR/siris-server.crt" "$STAGED_CERT"
install -m 600 "$WORK_DIR/siris-server.key" "$STAGED_KEY"

# Replace the server certificate and key.
mv -f -- "$STAGED_CERT" "$SERVER_CERT"
mv -f -- "$STAGED_KEY" "$SERVER_KEY"

echo
echo "SIRIS server certificate renewed successfully."
echo "LAN IP: $LAN_IP"
echo "Backup: $BACKUP_DIR"
echo "CA private key remains outside the repository."
echo "Restart Nginx after separately validating the configuration."
