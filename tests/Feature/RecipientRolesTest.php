<?php

use Arzcode\SharedSecrets\Models\SharedSecret;
use Arzcode\SharedSecrets\Pages\ManageSharedSecrets;
use Arzcode\SharedSecrets\SharedSecretsPlugin;
use Arzcode\SharedSecrets\Support\Users;
use Arzcode\SharedSecrets\Tests\Fixtures\Language;
use Arzcode\SharedSecrets\Tests\Fixtures\User;
use Filament\Forms\Components\Select;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Livewire;

beforeEach(function(): void {
    $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
    $this->client = User::factory()->client()->create(['name' => 'Cleo Client']);

    $this->actingAs($this->admin);
});

/**
 * @param  array<array-key, mixed>|string|Closure|null  $roles
 */
function offerRecipientRoles(array|string|Closure|null $roles, ?Closure $filterUsing = null): void
{
    SharedSecretsPlugin::get()?->recipientRoles($roles, $filterUsing);
}

/**
 * @return Closure(Select): bool
 */
function listsRecipients(string ...$names): Closure
{
    return fn(Select $field): bool => array_values($field->getOptions()) === $names;
}

it('hides the role select unless roles are offered', function(): void {
    Livewire::test(ManageSharedSecrets::class)
        ->assertFormFieldHidden('recipient_role', 'form');
});

it('hides the role select when secrets cannot be targeted', function(): void {
    config()->set('testing.recipients', false);
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    Livewire::test(ManageSharedSecrets::class)
        ->assertFormFieldHidden('recipient_role', 'form');
});

it('narrows the recipients to the role picked and clears the recipient', function(): void {
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    Livewire::test(ManageSharedSecrets::class)
        ->assertFormFieldVisible('recipient_role', 'form')
        ->assertFormFieldExists('recipient_id', 'form', listsRecipients('Ada Admin', 'Cleo Client'))
        ->fillForm(['recipient_id' => $this->admin->getKey()], 'form')
        ->fillForm(['recipient_role' => 'client'], 'form')
        ->assertFormSet(['recipient_id' => null], 'form')
        ->assertFormFieldExists('recipient_id', 'form', listsRecipients('Cleo Client'));
});

it('searches only the users of the role picked', function(): void {
    User::factory()->client()->count(Users::OPTIONS_LIMIT)->create();
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    Livewire::test(ManageSharedSecrets::class)
        ->fillForm(['recipient_role' => 'admin'], 'form')
        ->assertFormFieldExists('recipient_id', 'form', fn(Select $field): bool => array_values($field->getSearchResults('Cleo')) === []
            && array_values($field->getSearchResults('Ada')) === ['Ada Admin']);
});

it('ignores a role that is not offered', function(): void {
    offerRecipientRoles(['admin' => 'Admin']);

    expect(SharedSecretsPlugin::get()?->getRecipientQueryModifier('client'))
        ->toBe(SharedSecretsPlugin::get()?->getRecipientQueryModifier());
});

it('filters with the closure given instead of the role column', function(): void {
    offerRecipientRoles(
        ['vip' => 'VIP'],
        filterUsing: fn(Builder $query, string $role) => $query->where('name', 'like', 'Cleo%')
    );

    Livewire::test(ManageSharedSecrets::class)
        ->fillForm(['recipient_role' => 'vip'], 'form')
        ->assertFormFieldExists('recipient_id', 'form', listsRecipients('Cleo Client'));
});

it('labels the roles of an enum', function(): void {
    offerRecipientRoles(RecipientRoleFixture::class);

    expect(SharedSecretsPlugin::get()?->getRecipientRoleOptions())->toBe([
        'admin'  => 'Administrator',
        'client' => 'Client'
    ]);
});

it('creates a targeted secret without storing the role', function(): void {
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    Livewire::test(ManageSharedSecrets::class)
        ->fillForm([
            'content'        => 'hunter2',
            'recipient_role' => 'client',
            'recipient_id'   => $this->client->getKey()
        ], 'form')
        ->call('create')
        ->assertHasNoFormErrors([], 'form');

    expect(SharedSecret::query()->sole())
        ->recipient_id->toEqual($this->client->getKey())
        ->getAttributes()->not->toHaveKey('recipient_role');
});

it('refuses a recipient outside the role picked', function(): void {
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    Livewire::test(ManageSharedSecrets::class)
        ->fillForm(['content' => 'hunter2', 'recipient_role' => 'client'], 'form')
        // A tampered request: the select never offers an admin once the role is client.
        ->set('data.recipient_id', $this->admin->getKey())
        ->call('create')
        ->assertHasFormErrors(['recipient_id'], 'form');

    expect(SharedSecret::query()->count())->toBe(0);
});

it('keeps the role filter on every user an orWhere in the recipient query lets through', function(): void {
    User::factory()->admin()->create(['name' => 'Sam Support', 'email' => 'sam@support.test']);
    SharedSecretsPlugin::get()?->recipientQuery(fn(Builder $query) => $query->where('name', 'like', 'Ada%')->orWhere('email', 'like', '%@support.test'));
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    expect(Users::options(SharedSecretsPlugin::get()?->getRecipientQueryModifier('client')))->toBe([])
        ->and(array_values(Users::options(SharedSecretsPlugin::get()?->getRecipientQueryModifier('admin'))))->toBe(['Ada Admin', 'Sam Support']);
});

it('keeps an orWhere in the role filter inside the recipient query', function(): void {
    SharedSecretsPlugin::get()?->recipientQuery(fn(Builder $query) => $query->where('role', 'client'));
    offerRecipientRoles(
        ['staff' => 'Staff'],
        filterUsing: fn(Builder $query) => $query->where('name', 'like', 'Ada%')->orWhere('name', 'like', 'Cleo%')
    );

    expect(array_values(Users::options(SharedSecretsPlugin::get()?->getRecipientQueryModifier('staff'))))->toBe(['Cleo Client']);
});

it('evaluates the roles once per request and again on the next one', function(): void {
    $calls = 0;
    offerRecipientRoles(function() use (&$calls): array {
        $calls++;

        return ['admin' => "Admin {$calls}"];
    });

    $plugin = SharedSecretsPlugin::get();

    expect($plugin?->getRecipientRoleOptions())->toBe(['admin' => 'Admin 1'])
        ->and($plugin?->getRecipientRoleOptions())->toBe(['admin' => 'Admin 1']);

    // What Octane and the queue worker do between requests and jobs.
    app()->forgetScopedInstances();

    expect($plugin?->getRecipientRoleOptions())->toBe(['admin' => 'Admin 2']);
});

it('forgets the roles read before they were configured', function(): void {
    expect(SharedSecretsPlugin::get()?->getRecipientRoleOptions())->toBe([]);

    offerRecipientRoles(['admin' => 'Admin']);

    expect(SharedSecretsPlugin::get()?->getRecipientRoleOptions())->toBe(['admin' => 'Admin']);
});

it('filters the recipients in the browser while every user fits in the options', function(): void {
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    Livewire::test(ManageSharedSecrets::class)
        ->assertFormFieldExists('recipient_id', 'form', fn(Select $field): bool => $field->hasDynamicOptions() && ! $field->hasDynamicSearchResults());
});

it('searches the database once the users exceed the options', function(): void {
    User::factory()->client()->count(Users::OPTIONS_LIMIT)->create();
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    Livewire::test(ManageSharedSecrets::class)
        ->assertFormFieldExists('recipient_id', 'form', fn(Select $field): bool => $field->hasDynamicSearchResults());
});

it('puts the role and the recipient on one row and the language on its own', function(): void {
    config()->set('shared-secrets.languages.source', Language::class);
    offerRecipientRoles(['admin' => 'Admin', 'client' => 'Client']);

    Livewire::test(ManageSharedSecrets::class)
        ->assertFormFieldExists('recipient_role', 'form', fn(Select $field): bool => $field->getColumnSpan('default') === 1)
        ->assertFormFieldExists('recipient_id', 'form', fn(Select $field): bool => $field->getColumnSpan('default') === 1)
        ->assertFormFieldExists('locale', 'form', fn(Select $field): bool => $field->getColumnSpan('default') === 'full');
});

it('puts the recipient and the language on one row without roles', function(): void {
    config()->set('shared-secrets.languages.source', Language::class);

    Livewire::test(ManageSharedSecrets::class)
        ->assertFormFieldExists('recipient_id', 'form', fn(Select $field): bool => $field->getColumnSpan('default') === 1)
        ->assertFormFieldExists('locale', 'form', fn(Select $field): bool => $field->getColumnSpan('default') === 1);
});

enum RecipientRoleFixture: string implements HasLabel
{
    case Admin = 'admin';
    case Client = 'client';

    public function getLabel(): string
    {
        return match ($this) {
            self::Admin  => 'Administrator',
            self::Client => 'Client'
        };
    }
}
