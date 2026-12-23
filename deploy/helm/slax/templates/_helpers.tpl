{{/*
Names. Every object is "<release>-<component>" (release "slax": slax-app, slax-reverb, ...).
*/}}
{{- define "slax.fullname" -}}
{{- .Release.Name | trunc 40 | trimSuffix "-" -}}
{{- end -}}

{{- define "slax.name" -}}
{{- printf "%s-%s" (include "slax.fullname" .ctx) .component -}}
{{- end -}}

{{- define "slax.labels" -}}
helm.sh/chart: {{ printf "%s-%s" .Chart.Name .Chart.Version }}
app.kubernetes.io/name: slax
app.kubernetes.io/instance: {{ .Release.Name }}
app.kubernetes.io/part-of: slax
app.kubernetes.io/managed-by: {{ .Release.Service }}
app.kubernetes.io/version: {{ .Values.image.tag | trunc 63 | quote }}
{{- end -}}

{{/* Selector labels of one component: (dict "ctx" $ "component" "app") */}}
{{- define "slax.selectorLabels" -}}
app.kubernetes.io/name: slax
app.kubernetes.io/instance: {{ .ctx.Release.Name }}
app.kubernetes.io/component: {{ .component }}
{{- end -}}

{{- define "slax.componentLabels" -}}
{{ include "slax.labels" .ctx }}
app.kubernetes.io/component: {{ .component }}
{{- end -}}

{{/*
Pods running the Laravel code with database access (app, queue, scheduler, migrations) carry
this label: the network policies let only them reach PostgreSQL, Redis and MinIO (Reverb, which
needs only Redis, is let into Redis by name).
*/}}
{{- define "slax.backendLabel" -}}
slax.yechpa.com/backend: "true"
{{- end -}}

{{/* ghcr.io/yechpa/slax-<name>:<tag>. (dict "ctx" $ "name" "app") */}}
{{- define "slax.image" -}}
{{- $v := .ctx.Values.image -}}
{{- $tag := required "image.tag is required: --set image.tag=<git commit SHA>" $v.tag -}}
{{- printf "%s/%s/slax-%s:%s" $v.registry $v.owner .name $tag -}}
{{- end -}}

{{- define "slax.publicHost" -}}
{{- required "publicHost is required (e.g. dev.slax.yechpa.com)" .Values.publicHost -}}
{{- end -}}

{{- define "slax.publicUrl" -}}
{{- printf "https://%s" (include "slax.publicHost" .) -}}
{{- end -}}

{{/* S3 endpoint the app uses: the in-cluster MinIO when enabled, else s3.endpoint (empty: AWS). */}}
{{- define "slax.s3Endpoint" -}}
{{- if .Values.minio.enabled -}}
{{- printf "http://%s:9000" (include "slax.name" (dict "ctx" . "component" "minio")) -}}
{{- else -}}
{{- .Values.s3.endpoint -}}
{{- end -}}
{{- end -}}

{{/* Endpoint in presigned download URLs (what browsers reach). */}}
{{- define "slax.s3PublicEndpoint" -}}
{{- if .Values.s3.publicEndpoint -}}
{{- .Values.s3.publicEndpoint -}}
{{- else if .Values.minio.enabled -}}
{{- printf "https://%s" (required "minio.ingress.host is required with MinIO" .Values.minio.ingress.host) -}}
{{- end -}}
{{- end -}}

{{/*
Origin file previews load from (CSP img-src): s3.filesOrigin; else the public endpoint's
origin; else, on AWS itself (no endpoint), the origin the SDK writes into presigned URLs:
https://<bucket>.s3.<region>.amazonaws.com (virtual-hosted style: a cross-site origin of the
bucket's own, never the app's), or https://s3.<region>.amazonaws.com with path-style URLs.
*/}}
{{- define "slax.filesOrigin" -}}
{{- $public := include "slax.s3PublicEndpoint" . -}}
{{- if .Values.s3.filesOrigin -}}
{{- .Values.s3.filesOrigin -}}
{{- else if $public -}}
{{- regexFind "^https?://[^/]+" $public -}}
{{- else if and (not .Values.minio.enabled) (not .Values.s3.endpoint) -}}
{{- if .Values.s3.usePathStyle -}}
{{- printf "https://s3.%s.amazonaws.com" .Values.s3.region -}}
{{- else -}}
{{- printf "https://%s.s3.%s.amazonaws.com" (include "slax.s3Bucket" .) .Values.s3.region -}}
{{- end -}}
{{- end -}}
{{- end -}}

{{/* The files bucket. Required: production's has a suffix of its own (deploy/aws/provision.sh). */}}
{{- define "slax.s3Bucket" -}}
{{- $bucket := required "s3.bucket is required (production: --set s3.bucket=<files bucket printed by deploy/aws/provision.sh>)" .Values.s3.bucket -}}
{{- if not (regexMatch "^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$" $bucket) -}}
{{- fail (printf "s3.bucket %q is not a DNS-compatible bucket name (lowercase letters, digits, hyphens)" $bucket) -}}
{{- end -}}
{{- $bucket -}}
{{- end -}}

{{/* Static S3 keys from the Secret, unless the instance role is used (never with MinIO). */}}
{{- define "slax.s3StaticKeys" -}}
{{- if and .Values.s3.useInstanceRole .Values.minio.enabled -}}
{{- fail "s3.useInstanceRole cannot be used with minio.enabled (MinIO needs its keys)" -}}
{{- end -}}
{{- if not .Values.s3.useInstanceRole -}}true{{- end -}}
{{- end -}}

{{/*
Non-secret configuration of the Laravel processes, as a YAML map. Used by the ConfigMap and,
inline, by the migration Job (a pre-upgrade hook runs before the ConfigMap is updated).
APP_ENV and APP_DEBUG are fixed: every cluster runs production code paths (never local/e2e).
*/}}
{{- define "slax.config" -}}
{{- $host := include "slax.publicHost" . -}}
{{- $url := include "slax.publicUrl" . -}}
{{- $s3Endpoint := include "slax.s3Endpoint" . -}}
{{- $s3PublicEndpoint := include "slax.s3PublicEndpoint" . -}}
APP_NAME: Slax
APP_ENV: production
APP_DEBUG: "false"
APP_URL: {{ $url | quote }}
LOG_CHANNEL: stack
LOG_STACK: "stderr,telegram"
LOG_LEVEL: {{ .Values.config.logLevel | quote }}
DB_CONNECTION: pgsql
DB_HOST: {{ include "slax.name" (dict "ctx" . "component" "postgres") | quote }}
DB_PORT: "5432"
DB_DATABASE: {{ .Values.postgres.database | quote }}
DB_USERNAME: {{ .Values.postgres.username | quote }}
REDIS_CLIENT: phpredis
REDIS_HOST: {{ include "slax.name" (dict "ctx" . "component" "redis") | quote }}
REDIS_PORT: "6379"
SESSION_DRIVER: redis-tiered
SESSION_SECURE_COOKIE: "true"
SESSION_LIFETIME: {{ include "slax.sessionLifetime" . | quote }}
CACHE_STORE: redis
QUEUE_CONNECTION: redis
BROADCAST_CONNECTION: reverb
REVERB_APP_ID: {{ .Values.reverb.appId | quote }}
REVERB_HOST: {{ include "slax.name" (dict "ctx" . "component" "reverb") | quote }}
REVERB_PORT: "8080"
REVERB_SCHEME: http
REVERB_SERVER_HOST: "0.0.0.0"
REVERB_SERVER_PORT: "8080"
REVERB_MAX_REQUEST_SIZE: "131072"
REVERB_ALLOWED_ORIGINS: {{ $host | quote }}
REVERB_APP_RATE_LIMITING_ENABLED: "true"
REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS: {{ required "reverb.rateLimit.maxAttempts is required" .Values.reverb.rateLimit.maxAttempts | toString | quote }}
REVERB_APP_RATE_LIMIT_DECAY_SECONDS: {{ required "reverb.rateLimit.decaySeconds is required" .Values.reverb.rateLimit.decaySeconds | toString | quote }}
REVERB_APP_RATE_LIMIT_TERMINATE: {{ ternary "true" "false" .Values.reverb.rateLimit.terminateOnLimit | quote }}
AWS_DEFAULT_REGION: {{ .Values.s3.region | quote }}
AWS_BUCKET: {{ include "slax.s3Bucket" . | quote }}
AWS_USE_PATH_STYLE_ENDPOINT: {{ ternary "true" "false" (or .Values.minio.enabled .Values.s3.usePathStyle) | quote }}
{{- with $s3Endpoint }}
AWS_ENDPOINT: {{ . | quote }}
{{- end }}
{{- with $s3PublicEndpoint }}
AWS_PUBLIC_ENDPOINT: {{ . | quote }}
{{- end }}
SCANNER_URL: {{ printf "http://%s:8000" (include "slax.name" (dict "ctx" . "component" "scanner")) | quote }}
GOOGLE_REDIRECT_URI: {{ printf "%s/auth/google/callback" $url | quote }}
SANCTUM_STATEFUL_DOMAINS: {{ $host | quote }}
SLAX_ENV_LABEL: {{ required "envLabel is required (Dev or Prod)" .Values.envLabel | quote }}
SLAX_DEMO_RESET_ENABLED: {{ ternary "true" "false" .Values.demo.resetEnabled | quote }}
SLAX_AUDIT_RETENTION_DAYS: {{ .Values.config.auditRetentionDays | quote }}
VAPID_SUBJECT: {{ include "slax.vapidSubject" . | quote }}
{{- if .Values.backup.enabled }}
SLAX_BACKUP_BUCKET: {{ .Values.backup.bucket | quote }}
SLAX_BACKUP_PREFIX: {{ .Values.backup.prefix | quote }}
{{- end }}
{{- range $key, $value := .Values.config.extraEnv }}
{{- if has $key (list "APP_ENV" "APP_DEBUG" "APP_KEY") }}
{{- fail (printf "config.extraEnv cannot set %s" $key) }}
{{- end }}
{{- if eq $key "SESSION_LIFETIME" }}
{{- fail "config.extraEnv cannot set SESSION_LIFETIME: use session.lifetimeMinutes" }}
{{- end }}
{{- if has $key (concat (include "slax.secretKeys" $ | fromYamlArray) (include "slax.optionalSecretKeys" $ | fromYamlArray) (list "AWS_ACCESS_KEY_ID" "AWS_SECRET_ACCESS_KEY" "AWS_SESSION_TOKEN" "TURNSTILE_SITE_KEY")) }}
{{- fail (printf "config.extraEnv cannot set %s: it is a secret (%s)" $key $.Values.secretName) }}
{{- end }}
{{ $key }}: {{ $value | quote }}
{{- end }}
{{- end -}}

{{/* SESSION_LIFETIME: session.lifetimeMinutes, a whole number of minutes, at least 1. */}}
{{- define "slax.sessionLifetime" -}}
{{- $minutes := required "session.lifetimeMinutes is required (minutes; 20160 = 14 days)" .Values.session.lifetimeMinutes -}}
{{- $wrong := printf "session.lifetimeMinutes must be a whole number of minutes, at least 1 (got %v)" $minutes -}}
{{- if not (or (kindIs "float64" $minutes) (kindIs "int64" $minutes) (kindIs "int" $minutes)) -}}
{{- fail $wrong -}}
{{- end -}}
{{- if or (lt (float64 $minutes) 1.0) (ne (float64 $minutes) (float64 (int64 $minutes))) -}}
{{- fail $wrong -}}
{{- end -}}
{{- int64 $minutes -}}
{{- end -}}

{{/*
Keys of the hand-made Secret (secretName) the Laravel processes read. Required ones first.
The S3 keys only without the instance role (s3.useInstanceRole).
*/}}
{{- define "slax.secretKeys" -}}
- APP_KEY
- DB_PASSWORD
- REDIS_PASSWORD
- REVERB_APP_KEY
- REVERB_APP_SECRET
{{- if include "slax.s3StaticKeys" . }}
- AWS_ACCESS_KEY_ID
- AWS_SECRET_ACCESS_KEY
{{- end }}
- GOOGLE_CLIENT_ID
- GOOGLE_CLIENT_SECRET
- TURNSTILE_SECRET
{{- end -}}

{{/*
Optional: alerts are off without the Telegram pair; no administrator without ADMIN_EMAILS;
no Claudette (slax:agents:install refuses) without SLAX_CLAUDETTE_OWNER_EMAIL, her owner (personal data);
Web Push is off without the VAPID pair (the public key is not secret, but the pair is kept
together, and rotated together).
*/}}
{{- define "slax.optionalSecretKeys" -}}
- ADMIN_EMAILS
- SLAX_CLAUDETTE_OWNER_EMAIL
- TELEGRAM_BOT_TOKEN
- TELEGRAM_CHAT_ID
- VAPID_PUBLIC_KEY
- VAPID_PRIVATE_KEY
{{- end -}}

{{/* VAPID_SUBJECT: push.subject (mailto: or https:), else the public URL. */}}
{{- define "slax.vapidSubject" -}}
{{- $subject := .Values.push.subject | default (include "slax.publicUrl" .) -}}
{{- if not (regexMatch "^(mailto:[^\\s@]+@[^\\s@]+|https://[^\\s]+)$" $subject) -}}
{{- fail (printf "push.subject %q must be a mailto: address or an https:// URL" $subject) -}}
{{- end -}}
{{- $subject -}}
{{- end -}}

{{- define "slax.secretRef" -}}
- name: {{ .key }}
  valueFrom:
    secretKeyRef:
      name: {{ .ctx.Values.secretName }}
      key: {{ .key }}
      {{- if .optional }}
      optional: true
      {{- end }}
{{- end -}}

{{/* env: entries of the Laravel processes' secrets. */}}
{{- define "slax.backendSecretEnv" -}}
{{- range $key := include "slax.secretKeys" . | fromYamlArray }}
{{ include "slax.secretRef" (dict "ctx" $ "key" $key) }}
{{- end }}
{{- range $key := include "slax.optionalSecretKeys" . | fromYamlArray }}
{{ include "slax.secretRef" (dict "ctx" $ "key" $key "optional" true) }}
{{- end }}
{{- end -}}

{{- define "slax.podSecurityContext" -}}
runAsNonRoot: true
fsGroup: {{ .fsGroup }}
seccompProfile:
  type: RuntimeDefault
{{- with .ctx.Values.appArmorLocalhostProfile }}
# A profile loaded on the node (deploy/dev/apparmor), instead of the runtime's default.
appArmorProfile:
  type: Localhost
  localhostProfile: {{ . | quote }}
{{- end }}
{{- end -}}

{{/* Every container: unprivileged, no capability, read-only root filesystem. Argument: the uid. */}}
{{- define "slax.containerSecurityContext" -}}
runAsNonRoot: true
runAsUser: {{ . }}
runAsGroup: {{ . }}
allowPrivilegeEscalation: false
privileged: false
readOnlyRootFilesystem: true
capabilities:
  drop: ["ALL"]
seccompProfile:
  type: RuntimeDefault
{{- end -}}

{{/* Pod fields shared by every workload. */}}
{{- define "slax.podCommon" -}}
serviceAccountName: {{ include "slax.fullname" . }}
automountServiceAccountToken: false
enableServiceLinks: false
{{- with .Values.imagePullSecrets }}
imagePullSecrets:
  {{- toYaml . | nindent 2 }}
{{- end }}
{{- end -}}

{{/*
initContainers: entry that holds a Laravel pod until Redis answers PONG. After a node reboot
every pod starts at once and Redis needs some seconds to load its append-only file; without
it the first connections fail with "Connection refused" and each one sends a Telegram alert.
*/}}
{{- define "slax.waitForRedis" -}}
- name: wait-for-redis
  image: {{ .Values.redis.image }}
  imagePullPolicy: IfNotPresent
  command:
    - sh
    - -c
    - until redis-cli -h {{ include "slax.name" (dict "ctx" . "component" "redis") }} -p 6379 ping 2>/dev/null | grep -q PONG; do sleep 2; done
  env:
    # redis-cli reads the password from here.
    - name: REDISCLI_AUTH
      valueFrom:
        secretKeyRef:
          name: {{ .Values.secretName }}
          key: REDIS_PASSWORD
  securityContext:
    {{- include "slax.containerSecurityContext" 999 | nindent 4 }}
  resources:
    requests: { cpu: 10m, memory: 16Mi }
    limits: { cpu: 100m, memory: 64Mi }
{{- end -}}

{{/*
A Laravel process of the slax-app image: (dict "ctx" $ "name" "queue" "args" (list ...)
"resources" {...}). The configuration from the ConfigMap, the secrets by key (all of them, or
only "secretKeys" and "optionalSecretKeys" when given), writable storage/ and /tmp as emptyDir
volumes.
*/}}
{{- define "slax.phpContainer" -}}
- name: {{ .name }}
  image: {{ include "slax.image" (dict "ctx" .ctx "name" "app") }}
  imagePullPolicy: {{ .ctx.Values.image.pullPolicy }}
  {{- with .args }}
  args:
    {{- toYaml . | nindent 4 }}
  {{- end }}
  envFrom:
    - configMapRef:
        name: {{ include "slax.name" (dict "ctx" .ctx "component" "config") }}
  env:
    {{- if .secretKeys }}
    {{- range $key := .secretKeys }}
    {{- include "slax.secretRef" (dict "ctx" $.ctx "key" $key) | nindent 4 }}
    {{- end }}
    {{- range $key := .optionalSecretKeys }}
    {{- include "slax.secretRef" (dict "ctx" $.ctx "key" $key "optional" true) | nindent 4 }}
    {{- end }}
    {{- else }}
    {{- include "slax.backendSecretEnv" .ctx | trim | nindent 4 }}
    {{- end }}
  securityContext:
    {{- include "slax.containerSecurityContext" 10001 | nindent 4 }}
  resources:
    {{- toYaml .resources | nindent 4 }}
  volumeMounts:
    - name: storage
      mountPath: /var/www/html/storage
    - name: tmp
      mountPath: /tmp
{{- end -}}

{{- define "slax.phpVolumes" -}}
- name: storage
  emptyDir:
    sizeLimit: 256Mi
- name: tmp
  emptyDir:
    sizeLimit: 256Mi
{{- end -}}

{{- define "slax.configChecksum" -}}
checksum/config: {{ include "slax.config" . | sha256sum }}
{{- end -}}

{{/*
The uptime monitor's checks (deploy/monitoring/uptime.sh): "name=URL ..." through the
in-cluster Services, plus the public URL with monitor.checkPublicUrl.
*/}}
{{- define "slax.monitorChecks" -}}
{{- $checks := list
  (printf "app=http://%s/api/v1/health" (include "slax.name" (dict "ctx" . "component" "app")))
  (printf "reverb=http://%s:8080/up" (include "slax.name" (dict "ctx" . "component" "reverb")))
  (printf "postgres=pg://%s:5432" (include "slax.name" (dict "ctx" . "component" "postgres")))
  (printf "redis=redis://%s:6379" (include "slax.name" (dict "ctx" . "component" "redis"))) -}}
{{- if .Values.monitor.checkPublicUrl -}}
{{- $checks = append $checks (printf "public=%s/api/v1/health" (include "slax.publicUrl" .)) -}}
{{- end -}}
{{- join " " $checks -}}
{{- end -}}

{{/* env: of the backup and restore-check containers (deploy/backup/*.sh). */}}
{{- define "slax.backupEnv" -}}
{{- $bucket := required "backup.bucket is required with backup.enabled (--set backup.bucket=<backups bucket printed by deploy/aws/provision.sh>)" .Values.backup.bucket -}}
- name: BACKUP_BUCKET
  value: {{ $bucket | quote }}
- name: BACKUP_PREFIX
  value: {{ .Values.backup.prefix | quote }}
- name: AWS_REGION
  value: {{ .Values.s3.region | quote }}
- name: SLAX_ENV_LABEL
  value: {{ required "envLabel is required (Dev or Prod)" .Values.envLabel | quote }}
# The AWS CLI's cache and config, on the writable /tmp (read-only root filesystem).
- name: HOME
  value: /tmp
{{ include "slax.secretRef" (dict "ctx" . "key" "TELEGRAM_BOT_TOKEN" "optional" true) }}
{{ include "slax.secretRef" (dict "ctx" . "key" "TELEGRAM_CHAT_ID" "optional" true) }}
{{- end -}}
