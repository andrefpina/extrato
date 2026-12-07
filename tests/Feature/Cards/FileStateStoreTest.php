<?php

use App\Cards\Exceptions\StateNotSaved;
use App\Cards\State\FileStateStore;
use App\Cards\State\NullStateStore;
use Illuminate\Support\Facades\File;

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

it('has nothing under a key it never kept', function () {
    expect((new FileStateStore($this->dir))->get('coverflex.user_agent_token'))->toBeNull();
});

it('replaces the value under a key', function () {
    $store = new FileStateStore($this->dir);

    $store->put('coverflex.user_agent_token', 'old');
    $store->put('coverflex.user_agent_token', 'new');

    expect($store->get('coverflex.user_agent_token'))->toBe('new');
});

it('writes each value readable by its owner only', function () {
    $store = new FileStateStore($this->dir);

    $store->put('coverflex.user_agent_token', 'tok');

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

it('never puts a value in the system temporary folder when its own folder is read-only', function () {
    // tempnam() falls back to the system temporary folder when it can't
    // create the file where it is asked to.
    $store = new FileStateStore(readOnlyFolder($this->dir));
    $pattern = sys_get_temp_dir().'/.read-only-probe.*';

    expect(fn () => $store->put('read-only-probe', 'tok'))->toThrow(StateNotSaved::class)
        ->and(glob($pattern))->toBe([]);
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
