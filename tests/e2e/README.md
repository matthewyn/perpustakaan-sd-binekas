# QA browser smoke tests

Run these commands from the original repository, with the separate QA application
already running at `http://127.0.0.1:8081`.

Supply the synthetic QA administrator credentials through environment variables:

```sh
export QA_USERNAME=qaadmin
read -s 'QA_PASSWORD?QA password: '
export QA_PASSWORD
npm run test:smoke
```

The password prompt above uses zsh, the project's current local shell. Playwright
does not automatically load the PHP application's `.env` file.

The login smoke test runs in Chromium, Firefox, and WebKit. It verifies login,
session persistence after reload, logout, and the anonymous homepage. It accepts
CodeIgniter URLs both with and without `index.php`, on the configured QA origin.
It does not create borrowing or returning transactions.

To run one browser or inspect the generated report:

```sh
npm run test:smoke -- --project=chromium
npx playwright show-report
```

Reports, screenshots, and traces are generated in the ignored `playwright-report/`
and `test-results/` directories. Failure traces can contain submitted credentials;
keep these artifacts private.

On some macOS systems Firefox exits before the test starts with
`Could not find profile folder`. This is a browser launch failure, not a failed
login assertion. See the upstream investigation:
https://github.com/microsoft/playwright/issues/42768.
