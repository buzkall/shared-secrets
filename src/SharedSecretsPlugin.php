<?php

namespace Arzcode\SharedSecrets;

use Arzcode\SharedSecrets\Http\Middleware\ProtectRevealResponse;
use Arzcode\SharedSecrets\Pages\ManageSharedSecrets;
use Arzcode\SharedSecrets\Pages\RevealSharedSecret;
use Arzcode\SharedSecrets\Support\Enums;
use Arzcode\SharedSecrets\Support\RecipientRoleOptions;
use Arzcode\SharedSecrets\Support\SecretUrl;
use Arzcode\SharedSecrets\Support\Users;
use BackedEnum;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use LogicException;
use UnitEnum;

class SharedSecretsPlugin implements Plugin
{
    use EvaluatesClosures;

    public const string ID = 'shared-secrets';

    protected ?Closure $authorizeUsing = null;
    protected bool|Closure $canViewAllSecrets = false;
    protected bool|Closure $hasRecipients = true;
    protected ?Closure $modifyRecipientQueryUsing = null;
    protected ?Closure $recipientLabelUsing = null;

    /** @var array<array-key, mixed>|class-string<BackedEnum>|Closure|null */
    protected array|string|Closure|null $recipientRoles = null;

    protected ?Closure $filterRecipientsByRoleUsing = null;
    protected string $revealPath = 'secret';
    protected ?string $revealLogoHeight = '6rem';
    protected string|UnitEnum|Closure|null $navigationGroup = null;
    protected ?int $navigationSort = null;
    protected string|BackedEnum|Htmlable|null $navigationIcon = Heroicon::OutlinedKey;

    public static function make(): static
    {
        /** @var static $plugin */
        $plugin = app(static::class);

        return $plugin;
    }

    /**
     * The plugin of the current panel, or null on a panel that did not
     * register it.
     */
    public static function get(): ?static
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if (! $panel instanceof Panel || ! $panel->hasPlugin(static::ID)) {
            return null;
        }

        /** @var static $plugin */
        $plugin = $panel->getPlugin(static::ID);

        return $plugin;
    }

    public function getId(): string
    {
        return static::ID;
    }

    public function register(Panel $panel): void
    {
        $path = trim($this->revealPath, '/');

        if ($path === '' || $path === ManageSharedSecrets::SLUG) {
            throw new LogicException("The shared secrets reveal path [{$path}] must be filled and differ from the page slug.");
        }

        $panel
            ->pages([ManageSharedSecrets::class])
            ->routes(function() use ($path): void {
                // Public on purpose: the signature proves the link was issued here,
                // and the page itself restricts targeted secrets to their recipient.
                Route::get("{$path}/{secret}", RevealSharedSecret::class)
                    ->middleware(['signed', ProtectRevealResponse::class])
                    ->name(SecretUrl::ROUTE_NAME);
            });
    }

    public function boot(Panel $panel): void {}

    /**
     * Who may share secrets from this panel. Receives the authenticated user.
     * Defaults to every user who can access the panel.
     */
    public function authorize(?Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    public function isAuthorized(?Authenticatable $user = null): bool
    {
        $user ??= Filament::auth()->user();

        if ($user === null) {
            return false;
        }

        if (! $this->authorizeUsing instanceof Closure) {
            return true;
        }

        return (bool)$this->evaluate($this->authorizeUsing, ['user' => $user]);
    }

    /**
     * Let a user see the secrets sent by everyone instead of only their own.
     * The content stays unreadable and the link stays hidden either way, and
     * only its sender can revoke or delete a secret.
     */
    public function viewAllSecrets(bool|Closure $condition = true): static
    {
        $this->canViewAllSecrets = $condition;

        return $this;
    }

    public function canViewAllSecrets(): bool
    {
        return (bool)$this->evaluate($this->canViewAllSecrets, ['user' => Filament::auth()->user()]);
    }

    /**
     * Whether a secret can be targeted at a user of the site. When off, every
     * secret is for anyone with the link.
     */
    public function recipients(bool|Closure $condition = true): static
    {
        $this->hasRecipients = $condition;

        return $this;
    }

    public function hasRecipients(): bool
    {
        return (bool)$this->evaluate($this->hasRecipients);
    }

    /**
     * Narrow down who can be picked as a recipient. Receives the user query.
     */
    public function recipientQuery(?Closure $callback): static
    {
        $this->modifyRecipientQueryUsing = $callback;

        return $this;
    }

    /**
     * The recipient query modifier, narrowed to the users holding a role when
     * one of the offered roles is given.
     */
    public function getRecipientQueryModifier(?string $role = null): ?Closure
    {
        $modifier = $this->modifyRecipientQueryUsing;

        if (blank($role) || ! array_key_exists($role, $this->getRecipientRoleOptions())) {
            return $modifier;
        }

        // Each part is grouped, so an orWhere in one never escapes the other.
        return function(Builder $query) use ($modifier, $role): void {
            Users::constrain($query, $modifier);
            Users::constrain($query, fn(Builder $query) => $this->filterRecipientsByRole($query, $role));
        };
    }

    /**
     * Offer a role select before the recipient, narrowing the users it lists.
     * Takes a backed enum class (labelled by getLabel() when it implements
     * HasLabel), a value => label array or a closure returning one. Users are
     * filtered on the user_role_attribute column from the config unless a
     * filterUsing closure is given, which receives the user query as $query
     * and the picked value as $role (for Spatie roles: $query->role($role)).
     *
     * @param  array<array-key, mixed>|class-string<BackedEnum>|Closure|null  $roles
     */
    public function recipientRoles(array|string|Closure|null $roles, ?Closure $filterUsing = null): static
    {
        $this->recipientRoles = $roles;
        $this->filterRecipientsByRoleUsing = $filterUsing;

        app(RecipientRoleOptions::class)->forget($this);

        return $this;
    }

    public function hasRecipientRoles(): bool
    {
        return $this->hasRecipients() && $this->getRecipientRoleOptions() !== [];
    }

    /**
     * Evaluated once per request, since a closure may query the database.
     *
     * @return array<string, string>
     */
    public function getRecipientRoleOptions(): array
    {
        return app(RecipientRoleOptions::class)->remember($this, $this->resolveRecipientRoleOptions(...));
    }

    /**
     * @return array<string, string>
     */
    protected function resolveRecipientRoleOptions(): array
    {
        $roles = $this->evaluate($this->recipientRoles);

        if (is_string($roles)) {
            if (! is_subclass_of($roles, BackedEnum::class)) {
                throw new LogicException('The shared secrets recipient roles must be a backed enum class, an array or a closure.');
            }

            return Enums::options($roles);
        }

        $options = [];

        foreach (is_array($roles) ? $roles : [] as $value => $label) {
            if (is_scalar($label) && filled($label)) {
                $options[(string)$value] = (string)$label;
            }
        }

        return $options;
    }

    /**
     * @param  Builder<Model>  $query
     */
    protected function filterRecipientsByRole(Builder $query, string $role): void
    {
        if ($this->filterRecipientsByRoleUsing instanceof Closure) {
            $this->evaluate($this->filterRecipientsByRoleUsing, ['query' => $query, 'role' => $role], [Builder::class => $query]);

            return;
        }

        $query->where(config()->string('shared-secrets.user_role_attribute', 'role'), $role);
    }

    /**
     * How a user reads in the recipient select, to tell apart users who share
     * a name. Receives the user as $user or $record. Defaults to the
     * user_title_attribute in the config.
     */
    public function recipientLabel(?Closure $callback): static
    {
        $this->recipientLabelUsing = $callback;

        return $this;
    }

    public function getRecipientLabel(Model $user): string
    {
        if (! $this->recipientLabelUsing instanceof Closure) {
            return Users::label($user);
        }

        $label = $this->evaluate($this->recipientLabelUsing, ['user' => $user, 'record' => $user], [Model::class => $user]);

        return is_scalar($label) && filled($label) ? (string)$label : Users::label($user);
    }

    /**
     * The URL segment, inside the panel path, of the link a reader opens.
     */
    public function revealPath(string $path): static
    {
        $this->revealPath = $path;

        return $this;
    }

    /**
     * The height of the brand logo on the page a reader opens, as a CSS
     * length. Null keeps the height the panel uses everywhere else.
     */
    public function revealLogoHeight(?string $height): static
    {
        $this->revealLogoHeight = $height;

        return $this;
    }

    public function getRevealLogoHeight(): ?string
    {
        // Only a plain CSS length ever reaches the page's style tag.
        return is_string($this->revealLogoHeight) && preg_match('/^\d+(\.\d+)?(px|rem|em|vh|%)$/', $this->revealLogoHeight) === 1
            ? $this->revealLogoHeight
            : null;
    }

    public function navigationGroup(string|UnitEnum|Closure|null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): string|UnitEnum|null
    {
        $group = $this->evaluate($this->navigationGroup);

        return is_string($group) || $group instanceof UnitEnum ? $group : null;
    }

    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function getNavigationSort(): ?int
    {
        return $this->navigationSort;
    }

    public function navigationIcon(string|BackedEnum|Htmlable|null $icon): static
    {
        $this->navigationIcon = $icon;

        return $this;
    }

    public function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return $this->navigationIcon;
    }
}
