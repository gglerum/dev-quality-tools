# Checking your project with Docker: a guide for students

This guide shows how to check the quality and security of your own project. You do not have to install any analysis
tool yourself: everything runs in Docker containers.

## What you get

You point the scanner at your project folder. It runs a set of tools that look for:

- **bugs**, such as calling a method that does not exist;
- **security problems**, such as user input that ends up in a SQL query;
- **old or vulnerable packages** in `composer.json` and `package.json`;
- **passwords and API keys** that were committed to git;
- **messy code**: formatting, spelling and code that can be written more simply.

The results appear in **SonarQube**, a website that runs on your own computer.

It works best with Laravel projects. Symfony and plain PHP projects work too.

## The idea: containers

A *container* is a small, separate environment that already has the right software in it. Everyone gets the same
tools in the same versions, and your own computer stays clean. An *image* is the template a container is started from.

We use three containers:

| Container | What it does | When it runs |
|---|---|---|
| `scanner` | Has all the tools. Checks your project and sends the results to SonarQube | Only during a scan, then it is removed |
| `sonarqube` | The website where you read the results | In the background |
| `db` | The database where SonarQube keeps its data | In the background |

```
your project folder
        │  (read only)
        ▼
    scanner  ── results ──►  sonarqube  ──►  db
        │                        ▲
        ▼                        │
 reports/<project>/        your browser: http://localhost:9000
```

The file `compose.yaml` describes these containers. **Docker Compose** reads it and starts them for you.

## What happens during a scan

1. The scanner makes a **copy** of your project. Your own folder is only read, never changed.
2. Files in your `.gitignore` are not copied, so your `.env`, `vendor/` and `node_modules/` stay behind.
   Changes you have not committed yet *are* copied.
3. It installs your packages (`composer install`, `npm ci` or `npm install`) and runs `npm run build` if your
   `package.json` has a `build` script.
4. It runs the tools.
5. It sends the results to SonarQube and saves the report files in `reports/<project folder name>/`.

## What you need

- **Docker Engine** with Docker Compose (see below).
- **git**.
- About **4 GB of free memory** and **8 GB of free disk space**.
- An internet connection.

**On Windows**, you use **WSL2**: a Linux system that runs inside Windows. Install Docker *inside* WSL2. You do
**not** need Docker Desktop. Run all commands in this guide in the WSL2 (Ubuntu) terminal, not in PowerShell or CMD.

This setup was tested on Linux in WSL2. macOS has not been tested; there you can use
[Docker Desktop](https://www.docker.com/products/docker-desktop/).

## Installing Docker in WSL2

Skip this if `docker compose version` already prints a version number in your Ubuntu terminal.

### 1. Install WSL2

If you do not have it yet, run this in PowerShell **as administrator**, then restart your computer:

```powershell
wsl --install -d Ubuntu
```

If Docker Desktop is installed, uninstall it, or turn off its WSL integration for Ubuntu. Otherwise the two get in
each other's way.

### 2. Install Docker Engine

In the Ubuntu terminal. These are the steps from the
[official Docker instructions](https://docs.docker.com/engine/install/ubuntu/):

```bash
# Add Docker's signing key
sudo apt update
sudo apt install ca-certificates curl
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc

# Add Docker's package source
sudo tee /etc/apt/sources.list.d/docker.sources <<EOF
Types: deb
URIs: https://download.docker.com/linux/ubuntu
Suites: $(. /etc/os-release && echo "${UBUNTU_CODENAME:-$VERSION_CODENAME}")
Components: stable
Architectures: $(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/docker.asc
EOF

# Install
sudo apt update
sudo apt install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

### 3. Use Docker without `sudo`

```bash
sudo usermod -aG docker $USER
```

Close the terminal, run `wsl --shutdown` in PowerShell, and open Ubuntu again. Then check that it works:

```bash
docker run hello-world
docker compose version
```

> Members of the `docker` group can do anything on your Linux system, just like with `sudo`.

## Setup (you only do this once)

### 1. Download this repository

Put it **next to** your projects, not inside one.

```bash
git clone https://github.com/gglerum/dev-quality-tools.git
cd dev-quality-tools
```

Run all `docker compose` and `./scan` commands in this guide from this folder.

### 2. Start SonarQube and build the scanner

```bash
docker compose up -d sonarqube
docker compose build scanner
```

The first time this downloads several gigabytes, so it can take a while. `-d` means "run in the background".

### 3. Create a token

A *token* is a kind of password that lets the scanner send results to SonarQube.

1. Open http://localhost:9000. SonarQube needs a minute or two to start; refresh if you see nothing yet.
2. Log in with username `admin` and password `admin`, and choose a new password.
3. Click your avatar (top right) → **My Account** → **Security**.
4. Create a token of type **Global Analysis Token** and copy it. You can only see it once.

### 4. Save the token

```bash
cp .env.example .env
```

Open `.env` in your editor and put the token after `SONAR_TOKEN=`:

```
SONAR_TOKEN=sqa_your_token_here
```

> **Never commit a token or password to git.** `.env` is already in `.gitignore` here.

## Scanning your project

Make sure SonarQube is running, then give `./scan` the path to your project:

```bash
docker compose up -d sonarqube
./scan ~/projects/my-app
```

When it is finished, open http://localhost:9000 and click your project. It has the same name as your folder.

### Running only part of the tools

A full scan can be slow. You can name the *categories* or *tools* you want:

```bash
./scan ~/projects/my-app sast            # one category
./scan ~/projects/my-app sast secrets    # two categories
./scan ~/projects/my-app phpstan         # one tool
```

| Category | Meaning | Tools |
|---|---|---|
| `sast` | Reads your code to find bugs and security problems, without running it | phpstan, psalm, psalm-taint, deptrac, semgrep |
| `dast` | Tests your app while it is running | zap |
| `sca` | Finds known vulnerabilities in the packages you use | composer-audit, npm-audit, trivy |
| `secrets` | Finds passwords and keys in your git history | gitleaks |
| `style` | Formatting, linting and spelling | pint, prettier, eslint, cspell |
| `quality` | Suggests simpler or more modern code, checks types | rector, types |
| `tests` | Runs your tests and checks how good they are | phpunit, infection, vitest |
| `deploy` | Checks that a Laravel app can be deployed | migrations, deploy-check |

SonarQube shows the results of your **latest** scan. After scanning only a few tools, findings of the other tools
can disappear from the website until you do a full scan again.

## Reading the results

### In the terminal

At the end you see a summary:

```
  phpstan         1
  psalm           ok
  eslint          skipped
```

- `ok`: the tool found nothing that makes it fail.
- A **number**: the tool found something, or it crashed. Scroll up to the `=== phpstan` heading to read why.
- `skipped`: the tool does not apply to your project. For example, `eslint` without an ESLint config. This is fine.

### In SonarQube

Open your project and go to **Issues**. Click an issue to see the file, the line and an explanation.

The **Quality Gate** is SonarQube's pass/fail verdict. By default it only looks at code that is *new* since an earlier
scan, so your **first scan passes even if there are problems**. Look at the Issues, not only at the green label.

### Report files

Every scan also writes files to `reports/<project folder name>/`. The old ones are replaced.

### Where to start

Do not try to fix everything at once. A good order:

1. **Secrets.** If a real password or key is in git, change it at the service it belongs to. Deleting the line is
   not enough, because git remembers it.
2. **Security problems** (psalm-taint, semgrep, zap).
3. **Vulnerable packages:** update them.
4. **Bugs** (phpstan, psalm) and failing tests.
5. **Style.** In PHP, `vendor/bin/pint` fixes most of it if your project has Pint installed.

A tool can be wrong. Read the explanation and understand the problem before you change your code.

## Tests and the database

The scanner has no MySQL or PostgreSQL server. For **Laravel** projects the tests therefore use **SQLite in memory**:
a temporary database that is gone after the scan. Your real database is never touched.

If a test only fails in the scanner, check whether it uses something that MySQL or PostgreSQL can do and SQLite cannot.

## Security testing with ZAP

ZAP visits your running app like a browser and checks what comes back.

- **Laravel:** you do not have to do anything. The scanner starts your app itself.
- **Other projects:** start your app first, then tell the scanner where it is:

  ```bash
  QUALITY_TOOLS_DAST_TARGET=http://host.docker.internal:8000 ./scan ~/projects/my-app dast
  ```

  Inside a container, `localhost` means *the container itself*. Use `host.docker.internal` to reach your computer.
  If it cannot connect, your app probably only listens on `127.0.0.1`.

ZAP results are **not** shown in SonarQube. Open `reports/<project folder name>/zap-report.html` in your browser.

> Only test applications that are yours, or that you have permission to test.

## Changing the settings

The scanner creates the tool config files it needs, only inside its copy. If your project has its own config
(for example `phpstan.neon`), the scanner uses yours.

To turn a tool off, add a file `.quality-tools.json` to **your project**:

```json
{
    "disabled": ["cspell", "infection"]
}
```

## Stopping and updating

```bash
docker compose stop          # stop SonarQube; your results are kept
docker compose up -d sonarqube   # start it again
```

To get the newest version of the tools:

```bash
git pull
docker compose build scanner
```

> `docker compose down -v` deletes **everything**, including your SonarQube password, token and results.

## When something goes wrong

| Problem | What to do |
|---|---|
| `Cannot connect to the Docker daemon` | Docker is not running: `sudo systemctl start docker`. If that says systemd is not running, add the lines `[boot]` and `systemd=true` to `/etc/wsl.conf`, then run `wsl --shutdown` in PowerShell |
| `permission denied` on the Docker socket | Do step 3 of [Installing Docker](#installing-docker-in-wsl2), including the restart of WSL |
| `permission denied` on `./scan` | Run `chmod +x scan` |
| http://localhost:9000 does not load | Wait two minutes. Still nothing: `docker compose logs sonarqube` |
| SonarQube keeps restarting | Run `sudo sysctl -w vm.max_map_count=524288`. WSL2 may also need [more memory](https://learn.microsoft.com/windows/wsl/wsl-config) (`memory=` in `.wslconfig`) |
| Port 9000 is already in use | Add `SONAR_PORT=9001` to `.env` and open http://localhost:9001 |
| `SonarQube: not sent` | `SONAR_TOKEN` is missing in `.env` |
| `Not authorized` | The token is wrong. Make a new one. A `SONAR_TOKEN` set in your terminal wins over `.env`; remove it with `unset SONAR_TOKEN` |
| Failed to resolve `sonarqube` | SonarQube is not running: `docker compose up -d sonarqube` |
| `Installing the dependencies or building the assets failed` | Scroll to the top of the output. Does `composer install` and `npm run build` work on a fresh clone of your project? Your project may also need a newer PHP: set `PHP_VERSION` in `.env` and build the scanner again |

## Be careful

The scanner **runs your project's code** (tests, `artisan`, the build), and it has access to the internet.
Only scan projects you trust.
