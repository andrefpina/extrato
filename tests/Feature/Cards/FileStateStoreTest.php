<?php

use App\Cards\Exceptions\StateNotSaved;
use App\Cards\State\FileStateStore;
use App\Cards\State\NullStateStore;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->parent = sys_get_temp_dir().'/extrato-state-'.bin2hex(random_bytes(6));
    $this->dir = $this->parent.'/state';
});

afterEach(function () {
    File::deleteDirectory($this->parent);
});

it('keeps a value under its key', function () {
    $store = new FileStateStore($this->dir);

    $store->put('coverflex.user_agent_token', 'tok');

    expect($store->get('coverflex.user_agent_token'))->toBe('tok')
        ->and(file_get_contents("{$this->dir}/coverflex.user_agent_token"))->toBe('tok');
});

it('reads values another store wrote to the same folder', function () {
    (new FileStateStore($this->dir))->put('coverflex.user_agent_token', 'tok');

    expect((new FileStateStore($this->dir))->get('coverflex.user_agent_token'))->toBe('tok');
});

it('counts a value it cannot read as none, and says so, naming the key and the folder but never the value', function () {
    $said = [];
    $store = new FileStateStore($this->dir, onUnreadable: function (string $message) use (&$said): void {
        $said[] = $message;
    });
    unreadableFile("{$this->dir}/coverflex.user_agent_token", 'device-token-1');

    expect($store->get('coverflex.user_agent_token'))->toBeNull()
        ->and($said)->toBe(["Could not read coverflex.user_agent_token from the state folder {$this->dir}."]);
});

it('counts a value it cannot read as none with no one to tell', function () {
    $store = new FileStateStore($this->dir);
    unreadableFile("{$this->dir}/coverflex.user_agent_token", 'device-token-1');

    expect($store->get('coverflex.user_agent_token'))->toBeNull();
});

it('has nothing under a key it never kept', function () {
    expect((new FileStateStore($this->dir))->get('coverflex.user_agent_token'))->toBeNull();
});

it('replaces the value under a key', function () {
    $store = new FileStateStore($this->dir);

    $store->put('coverflex.user_agent_token', 'old');
    $store->put('coverflex.user_agent_token', 'new');

    expect($store->get('coverflex.user_agent_token'))->toBe('new');
});

it('writes each value readable by its owner only, whatever the umask, and leaves the umask as it was', function () {
    $store = new FileStateStore($this->dir);
    $umask = umask(0);

    try {
        $store->put('coverflex.user_agent_token', 'tok');
        $after = umask();
    } finally {
        umask($umask);
    }

    expect(fileperms("{$this->dir}/coverflex.user_agent_token") & 0777)->toBe(0600)
        ->and($after)->toBe(0);
});

it('writes each value readable by its owner only, even when a default ACL on its folder would widen it', function () {
    $store = new FileStateStore($this->dir);
    wideningDefaultAcl($this->dir);

    $store->put('coverflex.user_agent_token', 'tok');
    clearstatcache();

    expect(fileperms("{$this->dir}/coverflex.user_agent_token") & 0777)->toBe(0600);
});

it('keeps a value readable by its owner only when it replaces a world-readable file', function () {
    $store = new FileStateStore($this->dir);
    file_put_contents("{$this->dir}/coverflex.user_agent_token", 'old');
    chmod("{$this->dir}/coverflex.user_agent_token", 0644);

    $store->put('coverflex.user_agent_token', 'new');

    expect(fileperms("{$this->dir}/coverflex.user_agent_token") & 0777)->toBe(0600);
});

it('creates its folder for its owner only', function () {
    new FileStateStore($this->dir);

    expect(fileperms($this->dir) & 0777)->toBe(0700);
});

it('leaves no temporary file behind', function () {
    $store = new FileStateStore($this->dir);

    $store->put('coverflex.user_agent_token', 'tok');

    expect(array_values(array_diff(scandir($this->dir), ['.', '..'])))->toBe(['coverflex.user_agent_token']);
});

it('leaves no temporary file behind when a write fails', function () {
    $store = new FileStateStore($this->dir);
    mkdir("{$this->dir}/coverflex.user_agent_token");

    expect(fn () => $store->put('coverflex.user_agent_token', 'tok'))
        ->toThrow(StateNotSaved::class, "Could not write coverflex.user_agent_token to the state folder {$this->dir}.")
        ->and(array_values(array_diff(scandir($this->dir), ['.', '..'])))->toBe(['coverflex.user_agent_token'])
        ->and(is_dir("{$this->dir}/coverflex.user_agent_token"))->toBeTrue();
});

it('refuses a value it cannot write to its folder, naming the folder but never the value', function () {
    $store = new FileStateStore(readOnlyFolder($this->dir));

    try {
        $store->put('coverflex.user_agent_token', 'device-token-1');
        $this->fail('put() wrote to a read-only folder.');
    } catch (StateNotSaved $e) {
        expect($e->getMessage())->toBe("Could not write coverflex.user_agent_token to the state folder {$this->dir}.")
            ->and($e->getMessage())->not->toContain('device-token-1');
    }

    expect(scandir($this->dir))->toBe(['.', '..']);
});

it('never creates a file in the system temporary folder, even for a moment, when its own folder is read-only', function () {
    // PHP's tempnam() falls back to the system temporary folder when it
    // can't create the file where it is asked to. A file created there,
    // even one removed at once, changes the folder's modification time,
    // so the store runs in its own process, with a system temporary folder
    // of its own whose time is set an hour back.
    $folder = readOnlyFolder($this->dir);
    $systemTemporary = "{$this->parent}/system-temporary";
    mkdir($systemTemporary);
    touch($systemTemporary, time() - 3600);
    clearstatcache();
    $before = filemtime($systemTemporary);

    $process = new Process([
        PHP_BINARY, '-d', "sys_temp_dir={$systemTemporary}", '-r',
        sprintf(<<<'PHP'
            require %s;
            try {
                (new App\Cards\State\FileStateStore(%s))->put('coverflex.user_agent_token', 'tok');
                echo 'saved';
            } catch (App\Cards\Exceptions\StateNotSaved) {
                echo 'not saved';
            }
            PHP, var_export(base_path('vendor/autoload.php'), true), var_export($folder, true)),
    ]);
    $process->run();
    clearstatcache();

    expect($process->getOutput())->toBe('not saved', $process->getErrorOutput())
        ->and(filemtime($systemTemporary))->toBe($before)
        ->and(scandir($systemTemporary))->toBe(['.', '..'])
        ->and(scandir($folder))->toBe(['.', '..']);
});

it('refuses a folder it cannot create, naming it', function () {
    readOnlyFolder($this->parent);

    expect(fn () => new FileStateStore($this->dir))
        ->toThrow(StateNotSaved::class, "Could not create the state folder {$this->dir}.");
});

it('forgets a value', function () {
    $store = new FileStateStore($this->dir);
    $store->put('coverflex.user_agent_token', 'tok');

    $store->forget('coverflex.user_agent_token');

    expect($store->get('coverflex.user_agent_token'))->toBeNull()
        ->and(file_exists("{$this->dir}/coverflex.user_agent_token"))->toBeFalse();
});

it('forgets a key it never kept', function () {
    $store = new FileStateStore($this->dir);

    $store->forget('coverflex.user_agent_token');

    expect($store->get('coverflex.user_agent_token'))->toBeNull();
});

it('refuses a key that is not a plain file name', function (string $key) {
    $store = new FileStateStore($this->dir);

    expect(fn () => $store->put($key, 'x'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $store->get($key))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $store->forget($key))->toThrow(InvalidArgumentException::class);
})->with([
    'parent folder' => '../escape',
    'sub-folder' => 'a/b',
    'upper case' => 'Token',
    'empty' => '',
    'trailing newline' => "token\n",
    'current folder' => '.',
    'parent folder alone' => '..',
]);

it('keeps nothing in the null store', function () {
    $store = new NullStateStore;

    $store->put('coverflex.user_agent_token', 'tok');

    expect($store->get('coverflex.user_agent_token'))->toBeNull();
});

it('marks the stored value as sensitive', function (string $store) {
    expect((new ReflectionParameter([$store, 'put'], 'value'))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([FileStateStore::class, NullStateStore::class]);
