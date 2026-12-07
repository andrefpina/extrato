# Security

extrato handles bank credentials and card movements, so security reports are welcome.

## Reporting a vulnerability

Report it privately, through GitHub's private vulnerability reporting: on the repository's **Security** tab, choose **Report a vulnerability**. Please don't open a public issue or pull request for it.

Describe the problem and how to reproduce it, with the demo provider or made-up data. Never send real credentials, tokens or movements, even your own.

This is a spare-time project, so there is no promised response time. Reports are read, and a fix goes into a new release. Only the latest release gets fixes.

## What extrato protects against

- **Credentials on disk.** Credentials come from the environment or a prompt and stay in memory. They are never written to a file, to the state folder or to the export.
- **Credentials in command lines.** There are no `--password` or `--code` options, because other programs on the same machine can read a command's arguments.
- **Someone reading your screen.** The password and code prompts hide what you type.
- **Leaks through errors and logs.**
  - The core never logs.
  - The commands write their own one-line error messages. They never print a response body, which can echo what was sent, or a URL with an account number.
  - An HTTP error shows only its status, and an unexpected error only its class.
  - With extrato's own `-v` (verbose, given after the image name when you use Docker), a stack trace shows files, lines and function names, never function arguments.
  - Every string parameter that carries a password, a code or a token is marked `#[\SensitiveParameter]`, so PHP hides it in its own traces too.
- **The password in a pending login.** A pending login can be stored and finished in another process, so it never holds the password, the username or a hash of the password.
- **Card numbers in output.** Account numbers in exports and labels are masked to their last 4 digits.
- **Other users on the same machine.** Files written with `--output` are `0600`. The Coverflex device token is written `0600`, in a folder created `0700`.
- **A half-written export.** `--output` writes to a temporary file and renames it once the export has succeeded, so a failure leaves an existing file as it was.
- **Secrets in the repository.** gitleaks scans every push in CI, and every commit with the pre-commit hook. Test fixtures are made up.
- **Running as root.** The Docker image runs as a user with uid 10001.

## What it doesn't protect against

- **A compromised machine.** Malware, a keylogger, or anyone who can act as your user can read your terminal, your environment and your files. Anyone who can run `docker` on your machine can read a running container's environment with `docker inspect`, including credentials passed with `-e`.
- **Your shell.** A password set with `export`, or typed into a command, can stay in the shell's memory and history. Use a password manager's command line, as the [README](README.md#keeping-credentials-safe) shows.
- **The provider's own security.** extrato uses the same internal APIs as the provider's website or app, over HTTPS. It can't make them safer, and it can't protect your account if the provider is breached.
- **The export once it's written.** An export is your movements in plain text. `0600` keeps other users on the machine out, but not a backup, a synced folder, or a copy you share. Output sent to standard output, as with `> file.csv`, is written with your shell's usual permissions.
- **The Coverflex device token.** With your password, it lets someone log in to Coverflex without a code. Keep its folder private, and delete the token file when you no longer need it.
- **A provider's terms.** Whether a provider allows access through its internal APIs is between you and the provider.
