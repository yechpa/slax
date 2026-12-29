# Bootstrapping the development cluster (`slax-dev`)

The development environment is a single-node k3s cluster on `slax-dev` (Ubuntu 24.04,
amd64), reachable **only over NetBird** (self-hosted, `https://netbird.yechpa.com`) at `https://dev.slax.yechpa.com`. Once this guide
is done, every push to `main` deploys itself:

```
push to main ──> Images (.github/workflows/images.yml)
                   builds slax-app / slax-web / slax-scanner for amd64 and arm64,
                   scans them, pushes ghcr.io/yechpa/slax-*:<sha>
             ──> Deploy dev (.github/workflows/deploy-dev.yml)
                   joins NetBird (ephemeral peer, group ci), helm upgrade --install,
                   GET /api/v1/health until 200, Telegram "[Dev] Deploy OK/FAILED <sha>"
```

Steps marked **YOU DO THIS** need your accounts, your server or your secrets: nothing in the
repository can do them for you. Commands run on `slax-dev` unless they say otherwise, from a
clone of the repository (it is public): `git clone https://github.com/yechpa/slax.git && cd slax`. Never
paste a secret into a command line, a file in the repository, an issue or a chat: the
commands below read secrets at hidden prompts.

Contents:
1. [Second disk](#1-second-disk-mntssd)
2. [k3s on the second disk](#2-k3s-on-the-second-disk)
3. [NetBird](#3-netbird)
4. [DNS and what is exposed](#4-dns-and-what-is-exposed)
5. [Helm](#5-helm)
6. [Caddy on the host (certificates by DNS-01)](#6-caddy-on-the-host-certificates-by-dns-01)
7. [Namespace and the CI deployer](#7-namespace-and-the-ci-deployer)
8. [Application secrets](#8-application-secrets)
9. [GitHub: environment, secrets, packages](#9-github-environment-secrets-packages)
10. [First deployment](#10-first-deployment)
11. [Verification checklist](#11-verification-checklist-end-to-end)
12. [Rollback](#12-rollback)
13. [Backups (dev)](#13-backups-dev)
14. [Rotating secrets](#14-rotating-secrets)
15. [Troubleshooting](#15-troubleshooting)
16. [Weekly updates, reboot and health report](#16-weekly-updates-reboot-and-health-report)

What the chart deploys (namespace `slax`): the web pod (nginx `slax-web` + PHP-FPM
`slax-app`), Reverb, one queue worker, one scheduler, the upload scanner, PostgreSQL 16,
Redis 7 and MinIO (dev only), a migration Job on every deploy and network policies. In
front, **as in production**: Caddy on the host (`deploy/aws/Caddyfile`) terminates TLS and
proxies to the web pod's Service on a fixed address (`10.43.0.80`); k3s runs without
Traefik and ServiceLB. Dev adds MinIO's files host (`deploy/dev/files.caddy`, `10.43.0.81`)
and gets its certificates by DNS-01, since it is not reachable from the Internet. See
`deploy/helm/slax/values.yaml` and `values-dev.yaml`.

The server is shared: it is the owner's home server (`yechpux`), which also runs other
services (file shares, a dashboard) on its LAN addresses. Slax keeps to its own: Caddy
listens on the **NetBird address only**, and nothing of Slax listens on the LAN but the
Kubernetes API, which the LAN guard (4.1) closes.

---

## 1. Second disk (`/mnt/ssd`)

Everything Kubernetes writes in bulk (container images, volumes) goes to the second disk,
never to the system disk. You already mounted it by UUID; check it.

**YOU DO THIS**

```sh
findmnt /mnt/ssd                       # must show the second disk's partition
grep -E '[[:space:]]/mnt/ssd[[:space:]]' /etc/fstab   # must start with UUID=..., not /dev/sdX
lsblk -f                               # the UUID in fstab is the partition mounted on /mnt/ssd
df -h /mnt/ssd
```

`UUID=` matters: device names (`/dev/sdb1`) can swap between boots. The fstab line should
carry `nofail` only if you accept booting without the disk; k3s is protected anyway (next
step).

## 2. k3s on the second disk

k3s is installed (v1.36.5, data directory `/mnt/ssd/k3s`). Make its configuration explicit
in `/etc/rancher/k3s/config.yaml` (read at every start, merged with any flags given at
install time).

**YOU DO THIS**

1. Find the node's NetBird address (step 3 installs NetBird if it is not there yet; come
   back here after it):

   ```sh
   sudo netbird status | grep 'NetBird IP'   # 10.200.x.y/16
   ```

2. Write the configuration (replace `10.200.x.y`):

   ```sh
   sudo install -d -m 0755 /etc/rancher/k3s /mnt/ssd/k3s-storage
   sudo tee /etc/rancher/k3s/config.yaml >/dev/null <<'EOF'
   # Containerd images, k3s state: on the second disk.
   data-dir: /mnt/ssd/k3s
   # Volumes (PostgreSQL, Redis, MinIO) of the local-path provisioner: also on the second
   # disk, outside the data directory, so reinstalling k3s never touches them.
   default-local-storage-path: /mnt/ssd/k3s-storage
   # The API server's certificate must name the address CI connects to over NetBird.
   tls-san:
     - 10.200.x.y
     - slax-dev
   write-kubeconfig-mode: "0600"
   EOF
   ```

3. Never start k3s without the disk (it would silently recreate an empty data directory on
   the system disk):

   ```sh
   sudo install -d /etc/systemd/system/k3s.service.d
   sudo tee /etc/systemd/system/k3s.service.d/mount.conf >/dev/null <<'EOF'
   [Unit]
   RequiresMountsFor=/mnt/ssd
   EOF
   sudo systemctl daemon-reload
   sudo systemctl restart k3s
   ```

4. Verify:

   ```sh
   systemctl show k3s -p RequiresMountsFor        # RequiresMountsFor=/mnt/ssd
   systemctl cat k3s | grep -E 'ExecStart|mount.conf'
   sudo k3s kubectl get nodes                      # Ready
   sudo du -sh /mnt/ssd/k3s/agent/containerd       # images are here
   sudo k3s kubectl -n kube-system get configmap local-path-config \
     -o jsonpath='{.data.config\.json}'; echo      # "paths":["/mnt/ssd/k3s-storage"]
   ```

   The setting that counts is `default-local-storage-path` in `config.yaml`: k3s writes
   `local-path-config` from it at every start. If the ConfigMap still shows another path,
   k3s was not restarted after the change (restart it), or someone edited the ConfigMap by
   hand: such an edit is overwritten at the next start, so never rely on it; revert it if you
   made one. No volume exists yet, so nothing has to move.

   What stays on the system disk: `/var/lib/kubelet` (pods' small `emptyDir` volumes, each
   capped by the chart) and `/var/log/pods` (container logs, rotated by the kubelet).

5. Optional, so `kubectl`/`helm` work without `sudo k3s` for your user:

   ```sh
   mkdir -p ~/.kube && sudo cat /etc/rancher/k3s/k3s.yaml > ~/.kube/config && chmod 600 ~/.kube/config
   ```

   The commands below write `sudo k3s kubectl`; with this file, plain `kubectl` does the same.

## 3. NetBird

The overlay network is the owner's self-hosted NetBird (`https://netbird.yechpa.com`). Its
"Default" All → All policy is **disabled**: a peer reaches only what a policy allows.

**YOU DO THIS** (dashboard, or the API with an admin's personal access token)

1. Groups `slax-dev` (the dev server) and `ci` (GitHub Actions runners; shared with
   production, runbook §3.2). Your own devices are in `Users`.
2. Policies (Access Control → Policies; TCP, one direction):

   | Name              | Source  | Destination | Ports    | What                                 |
   |-------------------|---------|-------------|----------|--------------------------------------|
   | ci to slax-dev    | `ci`    | `slax-dev`  | 443, 6443 | CI: the site's health and the Kubernetes API, nothing else |
   | Users to slax-dev | `Users` | `slax-dev`  | 443, 6443 | you: the site and `kubectl` (SSH stays on the LAN) |

   Put only your own devices in `Users`: a phone added there reaches the dev site at once.
3. Install NetBird on `slax-dev` (its package repository for Debian/Ubuntu) and join with a
   **one-off** setup key whose auto-assigned group is `slax-dev` (Setup Keys → Create; not
   ephemeral, a server must survive reboots). The key is read from a file, never typed on a
   command line:

   ```sh
   curl -fsSL https://pkgs.netbird.io/debian/public.key | sudo gpg --dearmor -o /usr/share/keyrings/netbird-archive-keyring.gpg
   echo 'deb [signed-by=/usr/share/keyrings/netbird-archive-keyring.gpg] https://pkgs.netbird.io/debian stable main' \
     | sudo tee /etc/apt/sources.list.d/netbird.list
   sudo apt-get update && sudo apt-get install -y netbird
   (umask 077; read -r -s -p 'Setup key: ' k; echo; printf '%s' "$k" > ~/.netbird-setup-key)
   sudo netbird up --management-url https://netbird.yechpa.com --hostname slax-dev \
     --setup-key-file ~/.netbird-setup-key
   shred -u ~/.netbird-setup-key
   sudo netbird status | grep 'NetBird IP'
   ```

   A peer joined with a setup key has no login expiry: nothing to disable.

   **NetBird's own firewall stays on.** With Traefik behind ServiceLB, NetBird dropped the
   traffic forwarded to the pods (kube-router rewrites the packet mark NetBird checks) and
   its firewall had to be disabled. Caddy on the host is a local process: NetBird's
   policies apply to it as to any service, so they are enforced per group again.

   On a host that is already a NetBird peer (the shared home server), do not join again:
   add that peer to the `slax-dev` group in the dashboard (Peers → the peer → Groups).
4. The setup key CI joins with: Setup Keys → Create, name `github-ci`, **reusable**,
   **ephemeral** (each run's peer is deleted 10 minutes after it goes offline), auto-assigned
   group `ci`, expiry one year. Keep it for step 9 (`NB_SETUP_KEY`). The workflows join with
   `.github/actions/netbird-join` (the NetBird client, pinned and checksum verified).

## 4. DNS and what is exposed

The dev site has a public name that resolves to a private (NetBird) address: only your peers
on NetBird can connect, and the certificate is obtained by DNS-01, so **no port is
open to the Internet**.

**YOU DO THIS**: in the DNS zone that holds `slax.yechpa.com` (Cloudflare), two `A`
records pointing to the server's NetBird IPv4 (`sudo netbird status | grep 'NetBird IP'`),
**DNS only** (not proxied):

| Name                         | Type | Value        | What                                   |
|------------------------------|------|--------------|----------------------------------------|
| `dev.slax.yechpa.com`        | A    | `10.200.x.y` | the app                                |
| `files.dev.slax.yechpa.com`  | A    | `10.200.x.y` | file downloads (MinIO, its own origin) |

Check from any machine: `dig +short dev.slax.yechpa.com` → `10.200.x.y`.

### 4.1 NetBird only: the LAN guard (mandatory)

Caddy listens on the NetBird address only (step 6), but the Kubernetes API listens on 6443
of **every** address of the node, the LAN address included. The LAN guard drops TCP 6443
arriving on the physical interfaces (a chain of its own, `SLAX-LAN-GUARD`, in the `mangle`
table; IPv4, and IPv6 when the host has it). Every other port is untouched: **SSH (22) and
the other services of the home server keep working from the LAN**, so the guard cannot lock
you out. k3s is made to require it, so the cluster never starts unguarded. NetBird's own
firewall (step 3) filters `wt0`: the guard leaves it alone.

**YOU DO THIS**

1. Your physical interfaces: every one that is not `lo`, `wt0`, `cni0`, `flannel.*`,
   `veth*`, nor a bridge of Docker or libvirt (`docker0`, `br-*`, `virbr*`), which must stay
   out of the list; e.g. `enp1s0`, and `wlp2s0` if Wi-Fi is up:

   ```sh
   ip -br link
   ```

2. Install the guard, its settings and its unit, and make k3s require it. `PORTS=6443`:
   ports 80 and 443 of the LAN belong to the home server's other services, not to Slax.

   ```sh
   sudo install -m 0755 deploy/dev/slax-lan-guard.sh /usr/local/sbin/slax-lan-guard
   printf '%s\n' 'LAN_INTERFACES="enp1s0"' 'PORTS=6443' | sudo tee /etc/default/slax-lan-guard   # your LAN interface(s), space separated
   sudo install -m 0644 deploy/dev/slax-lan-guard.service /etc/systemd/system/slax-lan-guard.service
   sudo tee /etc/systemd/system/k3s.service.d/lan-guard.conf >/dev/null <<'EOF'
   [Unit]
   Requires=slax-lan-guard.service
   After=slax-lan-guard.service
   EOF
   sudo systemctl daemon-reload
   sudo systemctl enable --now slax-lan-guard
   sudo slax-lan-guard status          # every interface "guarded (6443 dropped)"
   ```

3. Prove it, from **another machine on the LAN** (NetBird off on it, or another device),
   with `LAN_IP` the server's LAN address (`ip -br addr`):

   ```sh
   curl -k --max-time 5 https://LAN_IP:6443/version # must time out (exit code 28)
   ssh you@LAN_IP true                              # still works
   ```

   and from a device on NetBird: `curl https://dev.slax.yechpa.com/api/v1/health`
   answers (after step 10).

Changing the interface list (a USB adapter, Wi-Fi turned on, an interface gone): edit
`LAN_INTERFACES` in `/etc/default/slax-lan-guard`, then

```sh
sudo systemctl reload slax-lan-guard   # rebuilds the rules from the list; k3s keeps running
sudo slax-lan-guard status
```

Because k3s *requires* the guard, `systemctl stop`, `restart` or `disable --now
slax-lan-guard` **stop k3s as well** (k3s goes down first, then the rules are removed;
`restart` brings both back). Use `reload` for list changes, never `restart`.

If something goes wrong, from the machine's own console (keyboard and screen), or over SSH
(never blocked): `sudo systemctl disable --now slax-lan-guard` stops k3s and removes the
rules; k3s then refuses to start until the guard is back, or until you delete
`/etc/systemd/system/k3s.service.d/lan-guard.conf` (and `systemctl daemon-reload`).

Nothing is forwarded from the Internet to the home network (the router forwards no port).

## 5. Helm

**YOU DO THIS**: Helm 3.22.1 on the server (checksum checked; the same version CI uses):

```sh
cd /tmp
curl -fsSLO https://get.helm.sh/helm-v3.22.1-linux-amd64.tar.gz
echo "896cf63684a42a723d61c980369d6e588330927deb13676ca0d85006dd6da0ea  helm-v3.22.1-linux-amd64.tar.gz" | sha256sum -c -
tar -xzf helm-v3.22.1-linux-amd64.tar.gz linux-amd64/helm
sudo install -m 0755 linux-amd64/helm /usr/local/bin/helm && rm -rf linux-amd64 helm-v3.22.1-linux-amd64.tar.gz
helm version --short
```

Helm needs a kubeconfig: `~/.kube/config` from step 2.5, or prefix the commands with
`sudo KUBECONFIG=/etc/rancher/k3s/k3s.yaml`.

k3s must run **without Traefik and ServiceLB**, as in production: in
`/etc/rancher/k3s/config.yaml` (step 2),

```yaml
disable:
  - traefik
  - servicelb
```

then `sudo systemctl restart k3s`; `kubectl -n kube-system get pods` shows no `traefik`
nor `svclb-*` pod.

## 6. Caddy on the host (certificates by DNS-01)

The same Caddy and the same `Caddyfile` as production (`deploy/aws/Caddyfile`), with three
differences set by environment variables: certificates by DNS-01 (Let's Encrypt cannot reach
a NetBird address), listening on the NetBird address only, and the files site
(`deploy/dev/files.caddy`). DNS-01 needs a Caddy built with the `caddy-dns/cloudflare`
module: the official package installs the service, the user and the unit; the binary is
replaced by one built from the same release, with that module.

**YOU DO THIS**

1. A Cloudflare API token limited to *Zone → DNS → Edit* on the zone that holds
   `dev.slax.yechpa.com`, nothing else.

2. Caddy 2.11.7 (the version production pins), then the binary with the module, built in a
   container from Caddy's own builder image:

   ```sh
   cd /tmp
   curl -fsSLO https://github.com/caddyserver/caddy/releases/download/v2.11.7/caddy_2.11.7_linux_amd64.deb
   sudo apt-get install -y ./caddy_2.11.7_linux_amd64.deb && sudo apt-mark hold caddy
   docker run --rm -v /tmp:/out caddy:2.11.7-builder \
     xcaddy build v2.11.7 --with github.com/caddy-dns/cloudflare --output /out/caddy-cloudflare
   sudo dpkg-divert --local --rename --divert /usr/bin/caddy.packaged --add /usr/bin/caddy
   sudo install -m 0755 /tmp/caddy-cloudflare /usr/bin/caddy && rm /tmp/caddy-cloudflare
   caddy list-modules | grep dns.providers.cloudflare
   ```

   (`dpkg-divert` keeps a package upgrade from putting the module-less binary back.)

3. The configuration (the token at a hidden prompt, never on a command line):

   ```sh
   sudo install -m 0644 deploy/aws/Caddyfile /etc/caddy/Caddyfile
   sudo install -d -m 0755 /etc/caddy/sites.d
   sudo install -m 0644 deploy/dev/files.caddy /etc/caddy/sites.d/files.caddy
   sudo install -m 0600 deploy/dev/caddy.env.example /etc/caddy/slax.env
   sudo nano /etc/caddy/slax.env      # SLAX_BIND_ADDRESS = the NetBird IPv4; leave the token empty
   read -rs -p 'Cloudflare token: ' t; echo; printf 'CLOUDFLARE_API_TOKEN=%s\n' "$t" | sudo tee -a /etc/caddy/slax.env >/dev/null; unset t
   sudo sed -i '/^CLOUDFLARE_API_TOKEN=$/d' /etc/caddy/slax.env
   sudo install -d /etc/systemd/system/caddy.service.d
   sudo install -m 0644 deploy/dev/caddy-env.conf /etc/systemd/system/caddy.service.d/slax.conf
   sudo systemctl daemon-reload
   sudo bash -c 'set -a; . /etc/caddy/slax.env; caddy validate --config /etc/caddy/Caddyfile'
   sudo systemctl enable caddy && sudo systemctl restart caddy
   ```

4. Verify: `sudo ss -tlnp | grep caddy` shows `10.200.x.y:443` and `10.200.x.y:80`
   only; `journalctl -u caddy` shows both certificates obtained ("certificate obtained
   successfully"). Until step 10 deploys the app, the site answers 502.

## 7. Namespace and the CI deployer

From the repository's clone on the server (see the top of this guide):

**YOU DO THIS**

```sh
kubectl apply -f deploy/dev/deployer-rbac.yaml
```

This creates the namespace `slax` (Pod Security Standard *restricted* enforced: every Slax
pod complies) and the identity GitHub Actions deploys with: a ServiceAccount whose Role only
covers what the chart manages, in this namespace only (no cluster-wide access, no nodes, no
RBAC, no other namespace). It may create volume claims (the uptime monitor's) but never
delete one.

**Applying it again** is safe (the token Secret is kept) and is needed whenever the file
changes. In particular, **before the first deployment that includes the uptime monitor**
(`slax-monitor`, Task 14), run the `kubectl apply` above once more: the earlier Role could
not create its volume claim, and the deployment would fail and roll back.

Build its kubeconfig (the token stays in shell variables and a private file, never on a
command line):

```sh
NODE=10.200.x.y   # the NetBird IPv4 of slax-dev (listed in tls-san, step 2)
TOKEN="$(kubectl -n slax get secret slax-deployer-token -o jsonpath='{.data.token}' | base64 -d)"
CA="$(kubectl -n slax get secret slax-deployer-token -o jsonpath='{.data.ca\.crt}')"
umask 077
cat > /tmp/slax-deployer.kubeconfig <<EOF
apiVersion: v1
kind: Config
clusters:
  - name: slax-dev
    cluster:
      server: https://${NODE}:6443
      certificate-authority-data: ${CA}
users:
  - name: slax-deployer
    user:
      token: ${TOKEN}
contexts:
  - name: slax-dev
    context: {cluster: slax-dev, user: slax-deployer, namespace: slax}
current-context: slax-dev
EOF
unset TOKEN CA
KUBECONFIG=/tmp/slax-deployer.kubeconfig kubectl auth can-i create deployments -n slax        # yes
KUBECONFIG=/tmp/slax-deployer.kubeconfig kubectl auth can-i create deployments -n kube-system # no
base64 -w0 /tmp/slax-deployer.kubeconfig > /tmp/slax-deployer.kubeconfig.b64
```

Step 9 stores `/tmp/slax-deployer.kubeconfig.b64` as `DEV_KUBECONFIG`, then deletes both
files.

## 8. Application secrets

All secret values live in one Secret, `slax/slax-secrets`, created by hand. The chart only
refers to it by name; nothing secret is ever in the repository.

**YOU DO THIS** first, outside the server:

- **Google sign-in**: in Google Cloud Console, an OAuth client of type *Web application*
  (consent screen in production, scopes `openid email profile`). Authorized redirect URI:
  `https://dev.slax.yechpa.com/auth/google/callback` and the production one,
  `https://slax.yechpa.com/auth/google/callback` (docs/runbook.md §3.7).
- **Cloudflare Turnstile**: a widget (mode *Managed*) whose hostnames include
  `dev.slax.yechpa.com` (and later `slax.yechpa.com`). Cloudflare's always-pass test keys
  also work on dev if you prefer (sign-in then never challenges anyone).
- **Telegram** (optional, for alerts): the bot token and the chat id of your private chat
  with the bot. Dev and prod share them; every message starts with `[Dev]` or `[Prod]`.
- **Administrators** (optional): the Google addresses, comma separated (`ADMIN_EMAILS`).

Then on the server:

```sh
sudo deploy/dev/create-secrets.sh
```

It generates `APP_KEY`, `DB_PASSWORD`, `REDIS_PASSWORD`, `REVERB_APP_KEY`,
`REVERB_APP_SECRET` and the MinIO keys (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`), and
asks, without echo, for `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `TURNSTILE_SITE_KEY`,
`TURNSTILE_SECRET`, then optionally `ADMIN_EMAILS`, `SLAX_CLAUDETTE_OWNER_EMAIL`, `TELEGRAM_BOT_TOKEN`,
`TELEGRAM_CHAT_ID` (Enter skips). Values go to kubectl as files in a private temporary
directory that is deleted afterwards.

| Key | Required | Used by |
|---|---|---|
| `APP_KEY` | yes (generated) | Laravel encryption |
| `DB_PASSWORD` | yes (generated) | PostgreSQL, Laravel |
| `REDIS_PASSWORD` | yes (generated) | Redis, Laravel |
| `REVERB_APP_KEY` | yes (generated; public, sent to browsers) | Reverb, Laravel, the page |
| `REVERB_APP_SECRET` | yes (generated) | Reverb, Laravel |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | yes (generated for MinIO) | MinIO root user, Laravel |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | yes | Google sign-in |
| `TURNSTILE_SITE_KEY` | yes (public, sent to browsers) | the page |
| `TURNSTILE_SECRET` | yes | Laravel |
| `ADMIN_EMAILS` | no | administrators |
| `SLAX_CLAUDETTE_OWNER_EMAIL` | no (no Claudette without it) | the one person Claudette answers (`slax:agents:install`) |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` | no (no alerts without them) | alerts |

## 9. GitHub: environment, secrets, packages

**YOU DO THIS** (on your machine, with `gh` logged in as the repository owner, or in the
web UI).

1. Create the environment `dev` (Settings → Environments → New environment), with
   *Deployment branches and tags* limited to `main`. Its secrets are then only given to
   jobs deploying from `main`.

2. Its secrets (`gh` prompts for each value without echo):

   ```sh
   gh secret set NB_SETUP_KEY       --env dev --repo yechpa/slax   # the github-ci setup key (step 3.4)
   gh secret set TELEGRAM_BOT_TOKEN --env dev --repo yechpa/slax
   gh secret set TELEGRAM_CHAT_ID   --env dev --repo yechpa/slax
   ```

   And the deployer kubeconfig, from the server (copy the `.b64` file over SSH on the
   LAN, or run `gh` there), then delete it everywhere:

   ```sh
   gh secret set DEV_KUBECONFIG --env dev --repo yechpa/slax < /tmp/slax-deployer.kubeconfig.b64
   shred -u /tmp/slax-deployer.kubeconfig /tmp/slax-deployer.kubeconfig.b64
   ```

   | Secret | What |
   |---|---|
   | `NB_SETUP_KEY` | NetBird setup key `github-ci` (reusable, ephemeral, group `ci`) |
   | `DEV_KUBECONFIG` | base64 of the deployer kubeconfig (step 7) |
   | `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID` | deploy alerts (optional: without them, no alert) |

   The outside probe (`.github/workflows/external-probe.yml`, a slow safety net: see runbook §4.10) reuses the
   `NB_SETUP_KEY` and `TELEGRAM_*` secrets and the existing `ci to slax-dev` policy: nothing to add.

   The image workflow needs no secret: it pushes with the run's own `GITHUB_TOKEN`.

   Branch protection: the image checks are named `build app (amd64)`, `build web (arm64)`,
   ... (pull requests run only the `build` jobs; `push`, `manifest` and `tag` jobs run on
   `main` and tags). Require the `build …` checks (and CI's `lint`, `test`, `e2e`,
   `chart`, `secrets`) by these exact names; older names will never report.

3. After the first `Images` run on `main`, make the packages public (the cluster pulls
   them without credentials): github.com/yechpa?tab=packages → `slax-app` → Package
   settings → Change visibility → Public. Same for `slax-web`, `slax-scanner` and
   `slax-backup` (production's backups, and the uptime monitor in both clusters: until it is
   public, dev's `slax-monitor` pods stay in `ImagePullBackOff`). Check:
   `docker pull ghcr.io/yechpa/slax-app:<sha>` works while logged out.

## 10. First deployment

Do the first one by hand on the server, to watch it; afterwards CI does the same on every
push to `main`. Use the SHA of a `main` commit whose `Images` run succeeded (the newest:
`git ls-remote https://github.com/yechpa/slax.git refs/heads/main`).

```sh
SHA=<full commit sha>
helm upgrade --install slax deploy/helm/slax --namespace slax \
  -f deploy/helm/slax/values-dev.yaml --set image.tag="$SHA" \
  --atomic --wait --timeout 12m
kubectl -n slax get pods            # all Running; slax-migrate Completed
kubectl -n slax logs job/slax-migrate
journalctl -u caddy --since -10min | grep -i 'certificate obtained'   # both hosts (Caddy, step 6)
```

The release is created on first install; the migration Job runs after it (PostgreSQL is
part of the release) and then before every upgrade. `--atomic` rolls an upgrade back if
anything fails to become ready.

From a device on NetBird: `curl https://dev.slax.yechpa.com/api/v1/health` →
`{"status":"ok"}`.

## 11. Verification checklist (end to end)

Once steps 1-10 are done, check the whole chain (Task 12, step 5). Tick each line.

1. [ ] `make chart-lint` passes locally and the CI `chart` job is green on a pull request.
2. [ ] Merge a trivial pull request (e.g. a typo in a comment) into `main`.
3. [ ] Actions → **Images**: six builds (app, web, scanner × amd64, arm64) and three
       `manifest` jobs green; `docker buildx imagetools inspect ghcr.io/yechpa/slax-app:<sha>`
       lists `linux/amd64` and `linux/arm64`.
4. [ ] Actions → **Deploy dev** starts by itself after Images, joins NetBird, `helm
       upgrade` succeeds, the health check gets 200.
5. [ ] Telegram: `[Dev] Deploy OK: <short sha> is live on dev.` with a link to the run. In
       the run's log, the token appears nowhere (search the log for a few characters of
       it: no match; `***` at most).
6. [ ] NetBird dashboard → Peers: during the run an ephemeral `gha-<run id>-<attempt>` peer in
       the group `ci` appears; it is deleted about 10 minutes after the run.
7. [ ] `helm -n slax history slax` shows the new revision with the commit's SHA as image
       tag (`kubectl -n slax get deploy slax-app -o jsonpath='{..image}'`).
8. [ ] In a browser on NetBird, `https://dev.slax.yechpa.com`: valid certificate, sign in
       with Google, post in `#general`, open a thread, react, upload an image (its preview
       loads from `files.dev.slax.yechpa.com`), see another session's presence. DevTools →
       Console: no `Content-Security-Policy` violation; Network → WS: `/app/...` connected.
9. [ ] Headers: `curl -sI https://dev.slax.yechpa.com/ | grep -iE 'content-security|nosniff|referrer|permissions'`
       shows the CSP (`default-src 'self'`, `frame-ancestors 'none'`, ...), `nosniff`,
       `Referrer-Policy` and `Permissions-Policy`.
10. [ ] Reverb's HTTP API is not public: `curl -s -o /dev/null -w '%{http_code}\n' https://dev.slax.yechpa.com/apps/x/events` → `404`.
11. [ ] The scanner is reachable from the app only:
        `kubectl -n slax exec deploy/slax-scheduler -- php -r 'var_dump((bool) @fsockopen("slax-scanner", 8000, $e, $m, 3));'` → `bool(false)`;
        the same from `deploy/slax-app -c php` → `bool(true)`.
12. [ ] Not reachable outside NetBird: from a phone on mobile data with NetBird off,
        `https://dev.slax.yechpa.com` does not load.
12a. [ ] Not reachable from the LAN: from another LAN machine, `curl -k --max-time 5 https://<LAN IP>/`
        and `curl -k --max-time 5 https://<LAN IP>:6443/version` both time out, while
        `ssh <LAN IP>` still works; on the server `sudo slax-lan-guard status` says "guarded"
        for every interface, and after a reboot too.
13. [ ] Failure alert, once: in the NetBird dashboard, temporarily disable the `ci to slax-dev` policy;
        re-run the last *Deploy dev* run (Actions → Re-run jobs); it fails reaching the API
        and Telegram gets `[Dev] Deploy FAILED (failure): <sha>`. Enable it again.
14. [ ] An error reaches Telegram: `kubectl -n slax exec deploy/slax-app -c php -- php artisan tinker --execute 'logger()->error("bootstrap check");'`
        → a `[Dev]` alert (needs the Telegram keys in `slax-secrets`).
15. [ ] The uptime monitor runs every minute and sees everything:
        `kubectl -n slax logs -l app.kubernetes.io/component=monitor --tail=3` →
        `uptime: app=ok reverb=ok postgres=ok redis=ok disk:node=NN% disk:volumes=NN%` (on
        slax-dev the volumes are on `/mnt/ssd`, so two disks). Its alert path, once:
        `kubectl -n slax scale deploy slax-reverb --replicas=0`, wait 3-4 minutes →
        `[Dev] DOWN: reverb failed 3 checks in a row (...)`; `--replicas=1` → one
        `[Dev] RECOVERED: reverb ...` within two minutes. (docs/runbook.md §4.10.)
15a. [ ] The heartbeat sees a dead server (runbook §4.10): the Secret has `MONITOR_HEARTBEAT_URL`
        (`sudo deploy/dev/create-secrets.sh set MONITOR_HEARTBEAT_URL`), the monitor log ends
        with `heartbeat=sent` and the `slax-dev` check is green on healthchecks.io. Then
        `sudo systemctl stop k3s`: within the grace period + 1 minute the service alerts;
        `sudo systemctl start k3s` and it recovers. (The outside probe, Actions → External
        probe → Run workflow, should say `uptime: external=ok`; it alerts only hours later.)

## 12. Rollback

Every deployment is a Helm revision. To go back to the previous one:

```sh
helm -n slax history slax              # REVISION, image tag (app version), status
helm -n slax rollback slax <REVISION> --wait --timeout 10m
```

Migrations are not undone by a rollback: they follow *expand then contract* (each one
compatible with the previous release's code), so the older pods run on the newer schema.
A failed `helm upgrade --atomic` (by hand or in CI) already rolls itself back.

## 13. Backups (dev)

None are scheduled: dev data is disposable (the demo content is re-seeded on every deploy).
Production's are in docs/runbook.md §4.3. A manual dump when you want one:

```sh
kubectl -n slax exec slax-postgres-0 -- sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' \
  > slax-dev-$(date +%F).dump
# Restore into the (running) dev database:
kubectl -n slax exec -i slax-postgres-0 -- sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists' \
  < slax-dev-YYYY-MM-DD.dump
```

Volumes live in `/mnt/ssd/k3s-storage` (one directory per volume). `helm uninstall slax`
keeps them (StatefulSet volume claims are never deleted by Helm); delete the claims
(`kubectl -n slax delete pvc --all`) to start from scratch.

## 14. Rotating secrets

- One application key: `sudo deploy/dev/create-secrets.sh set TELEGRAM_CHAT_ID` (any key),
  then `kubectl -n slax rollout restart deployment`. Do **not** rotate `DB_PASSWORD` or
  `REDIS_PASSWORD` this way: PostgreSQL keeps the password it was initialised with (change
  it in the database first with `ALTER ROLE`).
- The CI deployer token: `kubectl -n slax delete secret slax-deployer-token && kubectl apply -f deploy/dev/deployer-rbac.yaml`,
  then redo the kubeconfig (step 7) and `DEV_KUBECONFIG` (step 9).
- NetBird setup key `github-ci`: create a new one (step 3.4), update `NB_SETUP_KEY` in both environments, revoke the old one.

## 15. Troubleshooting

| Symptom | Look at | Usual cause |
|---|---|---|
| k3s stopped right after a guard command | `systemctl status k3s slax-lan-guard` | `stop`/`restart`/`disable` of `slax-lan-guard` stops k3s (it requires the guard); use `reload` for list changes, `sudo systemctl start k3s` |
| k3s does not start after a reboot | `systemctl status k3s`, `findmnt /mnt/ssd`, `systemctl status slax-lan-guard` | the disk is not mounted, or the LAN guard failed: by design (k3s requires both); fix the cause |
| Pods `ImagePullBackOff` | `kubectl -n slax describe pod <pod>` | packages still private on GHCR (step 9.3), or the SHA has no image (Images failed) |
| Pod `CreateContainerConfigError` | `kubectl -n slax describe pod <pod>` | a required key missing from `slax-secrets` (step 8) |
| `helm upgrade` fails in `pre-upgrade hooks` | `kubectl -n slax logs job/slax-migrate` | a migration failed; the release is rolled back, the old pods keep running |
| Queue or scheduler restarted once on a fresh pod (`Operation timed out` to Redis) | `kubectl -n slax logs <pod> --previous` | the network policy for a brand-new pod is applied a few seconds after it starts; harmless |
| No certificate (TLS error) | `journalctl -u caddy`, `dig +short TXT _acme-challenge.dev.slax.yechpa.com @1.1.1.1` | Cloudflare token rights or zone, a module-less Caddy binary (`caddy list-modules \| grep cloudflare`), or TXT propagation (wait) |
| Browser cannot resolve or reach `dev.slax.yechpa.com` | `dig +short dev.slax.yechpa.com`, `netbird status` | device not on NetBird, or not in `Users`; or a router/resolver with "DNS rebinding protection" drops private answers such as 10.200.0.0/16 (use another resolver, or a NetBird nameserver/DNS entry) |
| A new device (a phone) on NetBird reaches nothing on dev | `netbird status -d` shows it; its groups in the dashboard | the policies name their source groups: put the device in `Users`, or a group of its own with a policy to `slax-dev` on 443 only |
| 502 from Caddy | `kubectl -n slax get svc slax-app slax-minio` (ClusterIPs `10.43.0.80`, `10.43.0.81`), `curl -sI http://10.43.0.80/up` on the node | the app is not deployed yet, or another Service took the address (it is in the static band: only a manual edit can) |
| `Origin not allowed` on the WebSocket | Reverb log | the page's host is not `publicHost` (`REVERB_ALLOWED_ORIGINS`) |
| CI cannot reach the API (`10.200.x.y:6443 is not reachable over NetBird`) | the run's *Join NetBird* step (`netbird status --detail`), the policies | `ci to slax-dev` disabled, slax-dev offline, `DEV_KUBECONFIG` pointing elsewhere, or `tls-san` missing (x509 error) |
| Sign-in says "anti-bot check did not pass" | `kubectl -n slax logs deploy/slax-app -c php` | `TURNSTILE_SECRET` and `TURNSTILE_SITE_KEY` not from the same widget, or the widget does not list `dev.slax.yechpa.com` |

Useful commands:

```sh
kubectl -n slax get pods,jobs,pvc,svc
kubectl -n slax logs deploy/slax-app -c php        # Laravel (errors also go to Telegram)
kubectl -n slax logs deploy/slax-app -c web        # nginx access log
kubectl -n slax logs deploy/slax-reverb
kubectl -n slax exec -it deploy/slax-app -c php -- php artisan tinker
kubectl -n slax port-forward slax-minio-0 9001:9001   # MinIO console on http://localhost:9001
```

## 16. Weekly updates, reboot and health report

Every **Saturday at 04:00** (Israel time), when nobody uses the server, `slax-dev-care.timer`
installs the Ubuntu updates, new kernels included, and **reboots the server, every week, needed
or not**: each week proves that everything comes back by itself. About five minutes after the
boot, `slax-dev-care-after-reboot.service` checks and sends one Telegram message (`[Dev] Server
care done, everything works.`, or the list of what failed, with what was installed).

The checks:
- the units in `CARE_UNITS` (default k3s, NetBird, the LAN guard, Caddy);
- the node and the Slax pods;
- `https://dev.slax.yechpa.com/healthz` (200) and the certificate (at least 14 days left);
- the `CARE_URLS` that must answer 200: the server's other services, on a shared server;
- the disks (`/` and `/mnt/ssd`, alert at 80 %).

A missed Saturday (server off) is skipped, never caught up on a weekday. Runs as root; from the
clone of the repository:

```sh
sudo install -D -m 0644 deploy/backup/lib.sh /usr/local/lib/slax-dev-care/lib.sh
sudo install -m 0755 deploy/dev/slax-dev-care.sh /usr/local/sbin/slax-dev-care
sudo install -m 0644 deploy/dev/slax-dev-care.service deploy/dev/slax-dev-care.timer \
  deploy/dev/slax-dev-care-after-reboot.service /etc/systemd/system/
```

The Telegram keys go in a file only root can read. Type them at the hidden prompts (never in
a command line or a repository file; it is the same bot and chat as the `[Dev]` alerts):

```sh
sudo bash -c 'umask 077; read -rsp "Telegram bot token: " t; echo; read -rp "Chat id: " c
printf "TELEGRAM_BOT_TOKEN=%s\nTELEGRAM_CHAT_ID=%s\n" "$t" "$c" > /etc/slax-dev-care.env'
sudo chmod 0600 /etc/slax-dev-care.env
sudo systemctl daemon-reload
sudo systemctl enable --now slax-dev-care.timer
sudo systemctl enable slax-dev-care-after-reboot.service   # runs only after a care reboot
```

On a shared server, add its other services to the same file, e.g.:

```sh
CARE_UNITS="k3s netbird slax-lan-guard caddy docker smbd"
CARE_URLS="dashboard=https://10.0.0.233/health"
```

Try it once without installing anything, and read the message on Telegram:

```sh
sudo sh -c 'set -a; . /etc/slax-dev-care.env; slax-dev-care --check'
systemctl list-timers slax-dev-care.timer
```

(**`sudo systemctl start slax-dev-care` runs the weekly job now: updates, then a reboot**, and
the report about five minutes after the boot. `sudo slax-dev-care` alone installs the updates
and reports, without rebooting. `journalctl -u slax-dev-care -u slax-dev-care-after-reboot`
has the log, without the token.)
Without `/etc/slax-dev-care.env` the report is only printed in the journal.

## 17. AppArmor profile for the containers

On Ubuntu 26.04 (AppArmor 5) a container's processes carry the stacked label
`<profile>//&unconfined`, and the runtime's default profile stops them from signalling each
other. The kernel log shows `apparmor="DENIED" operation="signal" ...
peer="cri-containerd.apparmor.d//&unconfined"`, and:

- Postgres loops in crash recovery after an unclean shutdown (`could not signal for
  checkpoint: Permission denied`);
- tini cannot forward the stop signal to PHP: the app, queue, scheduler and Reverb are killed
  at the end of their grace period instead of stopping cleanly;
- the uptime monitor cannot stop its watchdog, nor a probe that hangs.

`values-dev.yaml` therefore runs every pod of the chart under `slax-container`, which must be
loaded on the host **before** the chart is deployed (otherwise the pods fail to start):

```sh
sudo install -m 0644 deploy/dev/apparmor/slax-container /etc/apparmor.d/slax-container
sudo apparmor_parser -r /etc/apparmor.d/slax-container
sudo aa-status | grep slax-container
```

Files in `/etc/apparmor.d` are loaded again at every boot. The earlier `slax-postgres`
profile is no longer used once this is deployed:
`sudo apparmor_parser -R /etc/apparmor.d/slax-postgres && sudo rm /etc/apparmor.d/slax-postgres`.
