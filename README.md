# Club de Algoritmia ESCOM IPN — Website

Static website repository for `algoritmia.escom.ipn.mx`. All site files live under `./raw/`.

---

## Deploying Without GitHub Actions (`deploy.sh`)

If you cannot use GitHub Actions, you can deploy changes directly from your local machine using [`deploy.sh`](./deploy.sh). The script interactively asks for your server credentials, uploads the file or folder you choose via `rsync` over SSH, and verifies with `curl` that the live webpage is responding.

### Requirements

Run `deploy.sh` **on your local machine** (from the repository root) with:
- `bash`
- `rsync`
- `curl`
- `ssh`
- *(Optional)* `sshpass` — only needed if you want to type your SSH password into the script's prompt. If you use an SSH key (recommended) or prefer `ssh`'s built-in password prompt, leave the script's password prompt blank and `sshpass` is not required.

### Recommended: Set up SSH Key Access First

1. Generate an SSH key locally if you don't already have one:
   ```bash
   ssh-keygen -t ed25519
   ```
2. Add your public key (`~/.ssh/id_ed25519.pub`) to the server:
   - **Via CyberPanel**: Go to **Security → Secure SSH → Add SSH Key** and paste the contents of `~/.ssh/id_ed25519.pub` *(this adds the key for the `root` user)*.
   - **Via terminal** (if password login is enabled):
     ```bash
     ssh-copy-id -p <ssh-port> <username>@<server-host>
     ```

### Usage

Make sure the script is executable (only needed once):

```bash
chmod +x deploy.sh
```

Run it from the repository root:

```bash
./deploy.sh
```

### Interactive Prompts Explained

| Prompt | Default | Description |
| :--- | :--- | :--- |
| **Server host (IP or domain)** | *(required)* | Your server IP or hostname. |
| **SSH port** | `22` | SSH port configured on your server. |
| **SSH username** | *(required)* | Linux user with SSH access (e.g. `root` if added via CyberPanel). |
| **SSH password** | *(blank)* | Hidden input. Leave blank to authenticate with your SSH key or `ssh`'s interactive prompt. |
| **Local file or folder to upload** | `./raw` | Path to a single file (e.g. `./raw/index.html`) or folder (e.g. `./raw` or `./raw/verano2024`). |
| **Remote destination path on server** | *(required)* | Target folder on the server (e.g. `/home/algoritmia.escom.ipn.mx/public_html`). |
| **Delete remote files not in '...'? (y/N)** | `n` | Shown only when uploading a folder. Answer `y` to mirror and delete remote files absent locally; keep `n` for safe partial updates. |
| **Public URL to verify after upload** | `https://algoritmia.escom.ipn.mx` | URL checked after upload to confirm the page is live. |

### Example Session

Uploading the full `./raw` directory:

```text
$ ./deploy.sh
=== Server Upload & Verify ===
Server host (IP or domain): <server-ip>
SSH port [22]: <ssh-port>
SSH username: root
SSH password (leave blank to use SSH key or interactive prompt):
Local file or folder to upload [./raw]: ./raw
Remote destination path on server: /home/algoritmia.escom.ipn.mx/public_html
Delete remote files not in './raw'? (y/N) [n]: n
Public URL to verify after upload [https://algoritmia.escom.ipn.mx]:
```

### Verification Output

After `rsync` finishes, `deploy.sh` requests the verification URL with `curl` and prints:
- **Final URL** (after any redirects)
- **HTTP Code** (expects `2xx`)
- **Time** (total response time)
- **Body Size** (must be greater than `0` bytes)

If the check passes, it prints `SUCCESS: Webpage is live and responding properly.` and exits with code `0`; otherwise it prints a warning and exits with code `1`.
