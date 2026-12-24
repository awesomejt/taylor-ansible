### Homelab Version Refresh (2026-12-21)

- Bumped every pin to the latest upstream release (owner chose "full latest", including majors): Technitium 15.6.2, Vault 2.2.2, n8n 3.6.8, LiteLLM v1.114.2, Open WebUI v0.14.3, AnythingLLM 1.21.0, Qdrant v1.21.0, Traefik v3.8.3, Grafana 13.4.0, Prometheus v3.17.0, Portainer 2.45.6, pgAdmin 9.20, LLDAP v0.6.4, Vikunja 2.9.1, Harbor 2.16.0, Valkey 9, Ollama 0.40.25, Nexus 3.98.1-01, GitHub runner 2.339.1, k3s v1.37.4+k3s1, Argo CD v3.6.7, cert-manager v1.22.0, ESO v3.0.0, plus the OpenCode toolchain and NVM 0.42.0.
- Harbor release assets are per-arch since 2.16 (`harbor-online-installer-v<ver>-<arch>.tgz`): new `harbor_arch` / `harbor_installer_file` vars. `harbor_config_version` must track the release (`_version` in harbor.yml).
- step-ca comes from the smallstep apt repo and is upgraded by the `updates` role. The step-ca role now restarts the daemon when `/proc/<pid>/exe` shows "(deleted)" (binary replaced under it).
- Vault unseal keys live on 192.168.50.13 in `~/secrets/vault-init.txt` (dir tightened to 0700 on 2026-12-21). Use 3 of the 5 keys. Pre-upgrade Raft data backup: `/var/backups/vault/vault-data-1.19.2-*.tgz` (root, 0600).
- 2026-12-21: the controller 192.168.50.11 (`genesis`) began segfaulting at random (python3.14 and perl, all CPUs, random addresses). Package files verify clean, and python3.14 crashes also appear on 192.168.50.53 and 192.168.50.9 the same day, so suspect the hypervisor's RAM. Do not run upgrade playbooks until this is fixed: a crash in the middle of a run can leave a service half-migrated.
- n8n 3 notes: `~/.n8n/binaryData` is renamed to `~/.n8n/storage` on first start (n8n will not start if both exist). Legacy nodes (Function, Function Item, Cron, Interval, Item Lists, Read/Write Binary File, legacy OpenAI, and others) are removed, and published workflows that use them will not activate. Run the 2.x Settings > Migration Report and back up `/opt/n8n/data` first.
- The remote `inventory.ini` had an `[ai_model_helpers]` group (192.168.50.112) that was missing locally. It is now in the local file, so a sync no longer drops it.
- LiteLLM images run as nonroot 65532:65532 (v1.114.2; v1.96.2 ran as root). The config is now `root:65532 0640` (`litellm_container_gid`). Without that, the container crash-loops with "Permission denied: /app/config.yaml".
- After a Technitium restart, systemd-resolved on clients can stay on the 8.8.8.8 fallback for the eth0 link (`taylor.lan` routing domain), so `*.taylor.lan` returns NXDOMAIN. Fix: `systemctl restart systemd-resolved`. This broke the Portainer readiness check on 2026-12-22.
- If a play fails after a template changed, its handlers are lost, and the rerun sees no change, so the container keeps the old image (happened to Portainer). Check `docker ps` image tags after a failed run.


### PostgreSQL / DNS / homelab host (2026-12-23)

- PostgreSQL role is now `roles/postgresql` (major from `postgresql_major_version`, default 19). Major upgrades go through `postgres-upgrade.yaml` (pg_upgradecluster copy mode, old cluster kept at start=manual on the next port). PGDG has no `postgresql-contrib-<major>` package for 19; contrib ships in `postgresql-<major>`. On these hosts postgresql-common did not auto-create `<new>/main` on package install, but the playbook handles it if it does.
- Technitium TSIG `sharedSecret` values must be passed as stored in Vault (`secret/k3s/external-dns`, already base64). The role used to `b64encode` them again, which broke ExternalDNS for every env. ESO reads the dev key from `secret/k3s/dev/external-dns-tsig` (same value as `secret/k3s/external-dns:dev`); stage/prod paths do not exist yet.
- The homelab-host memory corruption is not fixed by reboots: it came back within ~2 days. A genesis segfault is a host problem, not a genesis problem.

## OPNsense K3s gateway (2026-12-23)

- VM settings live in `pve/systems/core/opnsense.yaml`. This appliance uses an
  official installer and Proxmox network tags on three VirtIO NICs.
- `opnsense.yaml` manages the dedicated router from genesis. The policy is in
  `vars/common/opnsense.yaml`. The role owns the router's interface, gateway,
  and firewall settings. Use its Proxmox serial console for initial bootstrap
  and recovery.

## K3s dev VLAN migration (2026-12-24)

- The dev API name `k3s-dev-server.taylor.lan` now resolves to `192.168.20.11`.
  The dev node is VM 105 and its Netplan and Proxmox cloud-init settings use
  VLAN 20. The existing embedded etcd member's peer URL was moved in place.
- Dev DNS transfer and update ACLs and PostgreSQL client ACLs include VLAN 20.
  Argo CD uses GitHub SSH through OPNsense. The Traefik MetalLB address is
  `192.168.20.200`.
