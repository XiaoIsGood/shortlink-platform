#!/usr/bin/env python3
"""仅维护本项目的 IP 证书；使用 acme-tiny 5.0.3 的独立 IP 适配副本。"""
import os
import subprocess
import sys
from pathlib import Path

from acme_tiny_ip import get_crt

ADDRESS = '203.0.113.10'
PRIVATE = Path('/etc/shortlink-platform')
TLS = PRIVATE / 'tls'
CHALLENGE = Path('/www/server/nginx/html/.well-known/acme-challenge')


def command(args, **kwargs):
    return subprocess.run(args, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, **kwargs)


def main():
    if os.geteuid() != 0:
        raise RuntimeError('ROOT_REQUIRED')
    os.umask(0o077)
    TLS.mkdir(mode=0o700, parents=True, exist_ok=True)
    account = PRIVATE / 'acme/account.pem'
    key = TLS / 'private.pem'
    certificate = TLS / 'fullchain.pem'
    if certificate.exists():
        fresh = subprocess.run(['openssl', 'x509', '-checkend', '172800', '-noout', '-in', str(certificate)], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        if fresh.returncode == 0:
            print('本项目 IP 证书仍有效，暂不续期。')
            return
    for target in [account, key]:
        if not target.exists():
            command(['openssl', 'genrsa', '-out', str(target), '2048'])
            target.chmod(0o600)
    # 默认 IP 欢迎页仅新增临时验证文件，不更改共享 Nginx 或其他项目配置。
    CHALLENGE.mkdir(mode=0o755, parents=True, exist_ok=True)
    os.chmod(str(CHALLENGE.parent), 0o755)
    os.chmod(str(CHALLENGE), 0o755)
    csr = TLS / 'ip.csr'
    config = TLS / 'csr.cnf'
    config.write_text('[req]\ndistinguished_name=dn\nreq_extensions=ext\nprompt=no\n[dn]\nO=Shortlink Platform\n[ext]\nsubjectAltName=IP:' + ADDRESS + '\n')
    command(['openssl', 'req', '-new', '-sha256', '-key', str(key), '-out', str(csr), '-config', str(config)])
    # 令牌用于公开 HTTP-01，必须让已有 Nginx worker 读取；私钥权限不变。
    previous_mask = os.umask(0o022)
    try:
        pem = get_crt(str(account), str(csr), str(CHALLENGE))
    finally:
        os.umask(previous_mask)
    candidate = TLS / 'fullchain.next.pem'
    candidate.write_text(pem)
    command(['openssl', 'x509', '-noout', '-checkip', ADDRESS, '-in', str(candidate)])
    command(['openssl', 'x509', '-noout', '-checkend', '3600', '-in', str(candidate)])
    cert_public = command(['openssl', 'x509', '-pubkey', '-noout', '-in', str(candidate)]).stdout
    key_public = command(['openssl', 'pkey', '-pubout', '-in', str(key)]).stdout
    if cert_public != key_public:
        raise RuntimeError('CERTIFICATE_KEY_MISMATCH')
    candidate.chmod(0o644)
    candidate.replace(certificate)
    if (PRIVATE / 'baota-managed').is_file():
        # 仅明确接入宝塔后切换重载目标；先检查配置，再平滑重载现有 master。
        nginx = '/www/server/nginx/sbin/nginx'
        nginx_config = '/www/server/nginx/conf/nginx.conf'
        command([nginx, '-t', '-c', nginx_config])
        command([nginx, '-s', 'reload', '-c', nginx_config])
    else:
        active = subprocess.run(['systemctl', 'is-active', '--quiet', 'shortlink-platform-nginx.service'])
        if active.returncode == 0:
            command(['/www/server/nginx/sbin/nginx', '-t', '-p', '/srv/shortlink-platform/', '-c', '/etc/shortlink-platform/nginx.conf'])
            command(['systemctl', 'reload', 'shortlink-platform-nginx.service'])
    print('本项目 IP 证书已签发或续期。')


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('本项目 IP 证书操作失败：' + str(error), file=sys.stderr)
        sys.exit(1)
