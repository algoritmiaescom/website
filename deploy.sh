#!/usr/bin/env bash
set -euo pipefail

# Interactive deploy & verify script for algoritmia.escom.ipn.mx
# Uploads a chosen file or directory to the server and verifies the live URL.

require_cmd() {
  local cmd="$1"
  if ! command -v "$cmd" >/dev/null 2>&1; then
    echo "Error: '$cmd' is required but not installed." >&2
    exit 1
  fi
}

prompt_with_default() {
  local prompt_text="$1"
  local default_val="${2:-}"
  local result=""
  if [[ -n "$default_val" ]]; then
    read -rp "$prompt_text [$default_val]: " result
    echo "${result:-$default_val}"
  else
    read -rp "$prompt_text: " result
    echo "$result"
  fi
}

upload_target() {
  local local_path="$1"
  local remote_target="$2"
  local port="$3"
  local password="$4"
  local delete_extra="$5"

  local rsync_opts=(-avz --progress)
  if [[ "$delete_extra" =~ ^[Yy]$ ]] && [[ -d "$local_path" ]]; then
    rsync_opts+=(--delete)
  fi

  # Ensure trailing slash on directory sources so contents are synced cleanly
  if [[ -d "$local_path" ]]; then
    local_path="${local_path%/}/"
  fi

  local ssh_cmd="ssh -p ${port} -o StrictHostKeyChecking=accept-new"

  if [[ -n "$password" ]]; then
    if ! command -v sshpass >/dev/null 2>&1; then
      echo "Error: 'sshpass' is needed for non-interactive password auth." >&2
      echo "Install it (e.g. 'sudo apt install sshpass') or leave password blank to use SSH keys / interactive SSH prompt." >&2
      exit 1
    fi
    SSHPASS="$password" sshpass -e rsync "${rsync_opts[@]}" -e "$ssh_cmd" "$local_path" "$remote_target"
  else
    rsync "${rsync_opts[@]}" -e "$ssh_cmd" "$local_path" "$remote_target"
  fi
}

verify_url() {
  local url="$1"
  echo ""
  echo "Verifying live webpage: $url"

  local response
  response=$(curl -sS -L -o /tmp/deploy_verify_body.$$ -w "%{http_code} %{time_total} %{url_effective}" --max-time 15 "$url" || true)

  local status_code time_total final_url
  read -r status_code time_total final_url <<< "$response"

  local body_size=0
  if [[ -f /tmp/deploy_verify_body.$$ ]]; then
    body_size=$(wc -c < /tmp/deploy_verify_body.$$)
    rm -f /tmp/deploy_verify_body.$$
  fi

  echo "  Final URL : ${final_url:-$url}"
  echo "  HTTP Code : ${status_code:-000}"
  echo "  Time      : ${time_total:-0}s"
  echo "  Body Size : ${body_size} bytes"

  if [[ "${status_code:-000}" =~ ^2[0-9]{2}$ ]] && [[ "$body_size" -gt 0 ]]; then
    echo "SUCCESS: Webpage is live and responding properly."
    return 0
  else
    echo "WARNING: Webpage check failed or returned unexpected status (${status_code:-000})." >&2
    return 1
  fi
}

main() {
  require_cmd rsync
  require_cmd curl
  require_cmd ssh

  echo "=== Server Upload & Verify ==="
  local host port username password local_path remote_path public_url delete_extra

  host=$(prompt_with_default "Server host (IP or domain)")
  [[ -z "$host" ]] && { echo "Error: Server host is required." >&2; exit 1; }

  port=$(prompt_with_default "SSH port" "22")

  username=$(prompt_with_default "SSH username")
  [[ -z "$username" ]] && { echo "Error: Username is required." >&2; exit 1; }

  read -rsp "SSH password (leave blank to use SSH key or interactive prompt): " password
  echo ""

  local_path=$(prompt_with_default "Local file or folder to upload" "./raw")
  if [[ ! -e "$local_path" ]]; then
    echo "Error: Local path '$local_path' does not exist." >&2
    exit 1
  fi

  remote_path=$(prompt_with_default "Remote destination path on server")
  [[ -z "$remote_path" ]] && { echo "Error: Remote path is required." >&2; exit 1; }

  delete_extra="n"
  if [[ -d "$local_path" ]]; then
    delete_extra=$(prompt_with_default "Delete remote files not in '$local_path'? (y/N)" "n")
  fi

  public_url=$(prompt_with_default "Public URL to verify after upload" "https://algoritmia.escom.ipn.mx")

  echo ""
  echo "Uploading '$local_path' -> '${username}@${host}:${remote_path}' (port ${port})..."
  upload_target "$local_path" "${username}@${host}:${remote_path%/}/" "$port" "$password" "$delete_extra"

  # Clear password from memory as soon as upload finishes
  unset password

  verify_url "$public_url"
}

main "$@"
