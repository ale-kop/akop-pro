{{--
    Where to deploy lives on the deploying machine, never in the repository:
    ENVOY_HOST (an SSH host or alias), ENVOY_APP_DIR (the Laravel release on
    it) and, for the direct connection, ENVOY_DIRECT_DIR (the sidecar's home)
    and ENVOY_DIRECT_USER (its service user). ENVOY_APP_USER is the user
    php-fpm runs as, www-data unless set. ENVOY_REPOSITORY is where root
    fetches from, for a fork; the server needs no credential for this one.
--}}
@servers(['web' => getenv('ENVOY_HOST') ?: 'set-ENVOY_HOST'])

@setup
    $branch = $branch ?? 'main';

    $required = fn (string $name) => getenv($name) ?: throw new RuntimeException("{$name} is not set on this machine (see the top of Envoy.blade.php).");
    $appDir = $required('ENVOY_APP_DIR');
    $appUser = getenv('ENVOY_APP_USER') ?: 'www-data';

    // The SSH session is root, and php-fpm, the queue workers and the
    // scheduler are $appUser. Anything artisan writes —
    // the config/route/event/view/icon caches, the maintenance file, the day's
    // log — has to belong to the user that later *rewrites* it, or the next
    // view compiled or the next log line fails with a permission error that
    // looks like anything but a deploy problem. So every artisan call runs as
    // $appUser, and no root-run sudo needs a password to do it.
    $artisan = "sudo -u {$appUser} php artisan";

    // Composer and npm run code that came from the registries — plugins,
    // install scripts, the whole Vite build — and as root a single bad package
    // would own the machine, the direct connection's sessions included. So they
    // run as $appUser too. `-H` gives them that user's home for their caches.
    //
    // Git is the same case by another road: it runs what the repository tells
    // it to (hooks, `core.fsmonitor`, filters), and $appUser can write `.git`.
    // As root, whoever broke into the app would own the machine on the next
    // deploy. `git diff` and `git status` count, not only fetch and reset.
    $asApp = "sudo -H -u {$appUser}";

    // Git replaces any file of the tree, so all of it has to be $appUser's: what
    // somebody installed or pulled as root is handed over first. Run from inside
    // the folder, on `.`: a path below it could be a link $appUser planted, and
    // `-R` follows none it meets. `--from` is what leaves `.env` alone, which is
    // root's with $appUser's group.
    $handOver = "chown -R --from=root:root {$appUser}:{$appUser} .";

    // What root itself installs (the supervisor configuration, the sidecar) is
    // fetched from the repository into a folder only root can write, never
    // taken from $appDir: $appUser can write there, and a program planted in a
    // supervisor file runs as root. It leaves the path in `$src`, and the folder
    // goes when the task ends.
    $repository = getenv('ENVOY_REPOSITORY') ?: 'https://github.com/ale-kop/akop-pro.git';
    $checkout = "src=\$(mktemp -d) && trap 'rm -rf \"\$src\"' EXIT"
        ." && git clone --quiet --depth 1 --branch {$branch} {$repository} \"\$src/repo\""
        .' || { echo "==> ERROR: could not fetch the repository"; exit 1; }';

    // `envoy run deploy --direct` also updates the direct-connection sidecar.
    // Opt-in, because restarting it reconnects every seller's WhatsApp: worth it
    // when `direct-connection/` changed, noise when it did not. `pull` says which.
    $direct = (bool) ($direct ?? false);
    $directHome = $direct ? $required('ENVOY_DIRECT_DIR') : null;
    $directDir = $direct ? $directHome.'/app' : null;
    $directUser = $direct ? $required('ENVOY_DIRECT_USER') : null;
@endsetup

@story('deploy')
    pull
    composer
    npm
    artisan
    direct
@endstory

@task('pull', ['on' => 'web'])
    echo "==> Accessing {{ $appDir }}"
    cd {{ $appDir }}

    echo "==> Handing the tree to {{ $appUser }}"
    {{ $handOver }}

    echo "==> Putting application into maintenance mode"
    {{ $artisan }} down --refresh=15 --retry=10

    echo "==> Pulling {{ $branch }}"
    {{ $asApp }} git fetch origin {{ $branch }}
    {{ $asApp }} git reset --hard origin/{{ $branch }}

    {{-- HEAD@{1} is where the reset came from: the code that was running. --}}
    if ! {{ $asApp }} git diff --quiet HEAD@{1} HEAD -- direct-connection/ 2>/dev/null; then
        @if ($direct)
            echo "==> direct-connection/ changed — the sidecar is updated at the end (--direct)"
        @else
            echo "==> WARNING: direct-connection/ changed, and the sidecar keeps the old code. Update it with: envoy run direct --direct"
        @endif
    fi
@endtask

@task('composer', ['on' => 'web'])
    cd {{ $appDir }}

    echo "==> Installing PHP dependencies"
    {{ $asApp }} composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev
@endtask

@task('npm', ['on' => 'web'])
    cd {{ $appDir }}

    echo "==> Installing Node dependencies"
    {{ $asApp }} npm ci --prefer-offline

    echo "==> Compiling assets for production"
    {{ $asApp }} npm run build
@endtask

@task('artisan', ['on' => 'web'])
    cd {{ $appDir }}

    echo "==> Running migrations"
    {{ $artisan }} migrate --force --database=pgsql_migrations

    echo "==> Clearing and rebuilding caches"
    {{ $artisan }} config:cache
    {{ $artisan }} route:cache
    {{ $artisan }} view:cache
    {{ $artisan }} event:cache
    {{ $artisan }} icons:cache

    echo "==> Restarting queue workers"
    {{ $artisan }} queue:restart

    echo "==> Bringing application back online"
    {{ $artisan }} up

    echo "==> Deployment completed!"
@endtask

{{--
    The direct-connection sidecar, installed or updated as root, then restarted.

    It is built whole in root's own checkout — `npm ci` runs as root because
    the sidecar's user has no route to the registry — and given its ownership
    there, or the program cannot read its own code and supervisor answers
    `spawn error`. Only then is it copied over app/. Sessions live beside app/,
    outside what the rsync touches, so nobody is unpaired.

    The sidecar's home is root's, group-writable and sticky (1770): the service
    still creates its own files there, and cannot rename app/ away and leave a
    folder or a link of its own for root to write through. An app/ that is not
    root's own folder is refused for the same reason.
--}}
@task('direct', ['on' => 'web'])
    @if ($direct)
        echo "==> Updating the direct-connection sidecar"
        {{ $checkout }}

        chown root:{{ $directUser }} {{ $directHome }}
        chmod 1770 {{ $directHome }}
        mkdir {{ $directDir }} 2>/dev/null || true
        if [ "$(stat -c '%U %F' {{ $directDir }})" != "root directory" ]; then
            echo "==> ERROR: {{ $directDir }} is not root's own folder. Find out who replaced it before going on."
            exit 1
        fi

        cd "$src/repo/direct-connection" \
            && rm -rf test \
            && npm ci --ignore-scripts --omit=dev \
            && chown -R root:{{ $directUser }} . \
            && chmod -R u=rwX,g=rX,o= . \
            && rsync -a --delete ./ {{ $directDir }}/ \
            && supervisorctl restart akop-pro-direct \
            || { echo "==> ERROR: the sidecar was not updated — see the step above"; exit 1; }

        sleep 3
        supervisorctl status akop-pro-direct
        tail -3 /var/log/akop-pro-direct.log
    @else
        echo "==> direct-connection sidecar left as it was (envoy run deploy --direct updates it)"
    @endif
@endtask

{{--
    Rolls back the **code**, and deliberately not the schema.

    This used to end with `migrate:rollback`, which this project cannot run: no
    migration has a `down()` (see AGENTS.md). The Migrator guards each call with
    `method_exists`, so it reverts nothing — and deletes the row from the
    `migrations` table anyway. The schema stays exactly as it was while being
    marked as never applied, and the next deploy's `migrate --force` tries to
    create objects that already exist and dies.

    Leaving the schema alone is also the correct rollback in its own right. An
    additive migration (a new column, a new table) is inert to the previous
    version of the code, which simply does not select it. A migration that is
    *not* inert — a dropped column, a narrowed type — cannot be undone by a
    rollback either: the data is already gone. That case is a forward migration
    written on purpose, not a deploy command.
--}}
@task('rollback', ['on' => 'web'])
    cd {{ $appDir }}

    echo "==> Handing the tree to {{ $appUser }}"
    {{ $handOver }}

    echo "==> Putting application into maintenance mode"
    {{ $artisan }} down --refresh=15 --retry=10

    echo "==> Rolling back to previous commit"
    {{ $asApp }} git reset --hard HEAD~1

    echo "==> Recompiling assets"
    {{ $asApp }} composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev
    {{ $asApp }} npm ci --prefer-offline && {{ $asApp }} npm run build

    echo "==> Leaving the schema untouched (this project has no down() — see the note above)"

    echo "==> Rebuilding caches"
    {{ $artisan }} optimize
    {{ $artisan }} icons:cache

    echo "==> Restarting queue workers"
    {{ $artisan }} queue:restart

    echo "==> Bringing application back online"
    {{ $artisan }} up
@endtask

@task('cache:clear', ['on' => 'web'])
    cd {{ $appDir }}

    {{ $artisan }} config:clear
    {{ $artisan }} route:clear
    {{ $artisan }} view:clear
    {{ $artisan }} event:clear
    {{ $artisan }} cache:clear
    {{ $artisan }} icons:cache

    echo "==> Caches cleared"
@endtask

@task('down', ['on' => 'web'])
    cd {{ $appDir }}
    {{ $artisan }} down --refresh=15 --retry=10
@endtask

@task('up', ['on' => 'web'])
    cd {{ $appDir }}
    {{ $artisan }} up
@endtask

{{-- Outside the 'deploy' story: run manually (envoy run supervisor) only when the .conf changes. --}}
@task('supervisor', ['on' => 'web'])
    echo "==> Publishing supervisor configuration from {{ $branch }}"
    {{ $checkout }}
    sed -e "s#__APP_DIR__#{{ $appDir }}#g" -e "s#__APP_USER__#{{ $appUser }}#g" \
        "$src/repo/deploy/supervisor/akop-pro-queue.conf" > "$src/akop-pro-queue.conf"
    install -m 0644 "$src/akop-pro-queue.conf" /etc/supervisor/conf.d/akop-pro-queue.conf

    echo "==> Reloading supervisor"
    sudo supervisorctl reread
    sudo supervisorctl update

    {{-- The group, not a program name. The workers live in `[group:akop-pro]`
         precisely so that this task does not have to know how many lanes there
         are today: addressing `akop-pro-queue:*` broke the moment a second one
         was added, and broke as `ERROR (no such group)` after `update` had
         already done the real work — which reads like a failed deploy and was
         not one. --}}
    sudo supervisorctl restart akop-pro:

    echo "==> Supervisor updated"
    sudo supervisorctl status akop-pro:*
@endtask
