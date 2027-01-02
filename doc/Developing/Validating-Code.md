#### Validating Code

The GitHub pull request process runs automated build tests. These tests
make sure that the code has no error, that it obeys the standards, and
that the test suite builds correctly.

You can run these checks yourself before the pull request. The merge is
then faster.

> Run all these commands in the librenms directory. Run them as the
> librenms user, unless the text gives a different user.

Install composer. Skip this step if composer is already installed.

`curl -sS https://getcomposer.org/installer | php`

Composer is then in `/opt/librenms/composer.phar`.

Then install the dependencies:

`./composer.phar install`

After the installation of composer, run the code validation script:

`./lnms dev:check`

The output `Tests ok, submit away :)` means that the code is correct.
Any other output gives the information to correct the problems. Then
run the tests again.

#### Git Hooks

Git has a hook system. A hook starts a check at a given stage. Put
`./lnms dev:check` into your commit process.

Add `./lnms dev:check` to your `.git/hooks/pre-commit`:

    echo "/opt/librenms/lnms dev:check" >> /opt/librenms/.git/hooks/pre-commit
    chmod +x /opt/librenms/.git/hooks/pre-commit

#### Code Formatting

LibreNMS uses [Laravel Pint](https://laravel.com/docs/pint) to format PHP
code. The formatting rules are in
[pint.json](https://github.com/librenms/librenms/blob/master/pint.json).

To test the code format:

```bash
composer test:lint
```

To automatically format the code:

```bash
composer lint
```

You can also run Pint directly:

```bash
./vendor/bin/pint
```

#### Automatic Formatting in Forks

You can enable automatic code formatting in your GitHub fork:

1. Open your fork repository in GitHub.
2. Go to **Settings** > **Secrets and variables** > **Actions** > **Variables**.
3. Click **New repository variable**.
4. Set the name to `ENABLE_AUTO_FORMAT`.
5. Set the value to `true`.
6. Click **Add variable**.

When you push commits to your fork, a GitHub action formats your code and commits the changes.

