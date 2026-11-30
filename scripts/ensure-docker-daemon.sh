#!/usr/bin/env bash
set -euo pipefail

if docker info >/dev/null 2>&1; then
	exit 0
fi

printf '\033[31mDocker daemon is not running.\033[0m\n'

if [ ! -f /etc/resolv.conf ] || ! grep -q '^nameserver' /etc/resolv.conf 2>/dev/null; then
	printf '\033[33mHint: /etc/resolv.conf is missing or empty — Docker may fail to start.\033[0m\n'
	printf '  sudo tee /etc/resolv.conf <<EOF\nnameserver 1.1.1.1\nnameserver 8.8.8.8\nEOF\n\n'
fi

if [ -d /mnt/wsl/docker-desktop ] || [ -S /mnt/wsl/docker-desktop/shared-sockets/guest-services/docker.sock ] 2>/dev/null; then
	printf 'Docker Desktop is installed but the socket is missing.\n'
	printf 'Start **Docker Desktop** on Windows (WSL integration → Ubuntu), then retry.\n'
	exit 1
fi

if ! command -v dockerd >/dev/null 2>&1; then
	printf 'dockerd not found in WSL. Install Docker Engine or Docker Desktop.\n'
	exit 1
fi

printf 'Starting Docker Engine in WSL (needs sudo once per session)...\n'

if command -v systemctl >/dev/null 2>&1 && systemctl is-system-running >/dev/null 2>&1; then
	sudo systemctl start docker
else
	sudo service docker start
fi

for _ in $(seq 1 25); do
	if docker info >/dev/null 2>&1; then
		printf '\033[32mDocker daemon is running.\033[0m\n'
		exit 0
	fi
	sleep 1
done

printf '\033[31mCould not start Docker.\033[0m\n'
printf 'Try manually: sudo service docker start && docker ps\n'
printf 'Persistent fix (recommended): add to /etc/wsl.conf:\n'
printf '  [boot]\n  systemd=true\n'
printf 'Then in PowerShell: wsl --shutdown\n'
printf 'Reopen Ubuntu and run: sudo systemctl enable --now docker\n'
exit 1
