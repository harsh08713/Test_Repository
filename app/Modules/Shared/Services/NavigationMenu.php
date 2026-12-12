<?php

namespace App\Modules\Shared\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\PermissionRegistrar;

/**
 * The sidebar, worked out for one person from `config('zenvanta.navigation')`: only what exists and what they may open. The header search reads the same
 * list, so the menu and "go to" can never disagree. An item may name several permissions (`can` as a list: all are needed), route parameters (`params`),
 * and be `soon` (shown dimmed with a “Soon” tag, no link) for a module that is on the roadmap but not built.
 *
 * The tabs at the bottom of a phone or tablet screen are four items of this same menu (`tabs()`), so a tab can never lead somewhere the menu would not.
 */
final class NavigationMenu
{
    /** How many screens the bottom bar holds (then "Menu"). */
    public const TABS = 4;

    /** @var array<string, true>|null every registered permission name, read once */
    private ?array $known = null;

    /** @var array<int|string, array<string, true>> by user id: the permission names the person holds, read once */
    private array $held = [];

    /**
     * @return list<array{section: string, items: list<array{key: string|null, label: string, icon: string, url: string|null, active: bool, soon: bool}>}>
     */
    public function for(User $user, ?Request $request = null): array
    {
        $out = [];

        foreach ((array) config('zenvanta.navigation') as $section) {
            $items = [];

            foreach ($section['items'] as $item) {
                $soon = (bool) ($item['soon'] ?? false);

                if (! $soon && (empty($item['route']) || ! Route::has($item['route']))) {
                    continue;
                }

                if (! $this->allowed($user, $item['can'] ?? null)) {
                    continue;
                }

                $items[] = [
                    'key' => $soon ? null : self::keyOf($item),
                    'label' => $item['label'], 'icon' => $item['icon'], 'soon' => $soon,
                    'url' => $soon ? null : route($item['route'], $item['params'] ?? []),
                    'active' => ! $soon && $request !== null && $this->active($request, $item),
                ];
            }

            if ($items !== []) {
                $out[] = ['section' => $section['section'], 'items' => $items];
            }
        }

        return $out;
    }

    /**
     * The name a menu item is known by — what a person's tab choice stores (never a URL): its route, plus its parameters when it has any.
     *
     * @param  array<string, mixed>  $item  an entry of `config('zenvanta.navigation')`
     */
    public static function keyOf(array $item): string
    {
        $params = (array) ($item['params'] ?? []);
        ksort($params);

        return $item['route'].($params === [] ? '' : '?'.http_build_query($params));
    }

    /**
     * The tabs at the bottom of a phone or tablet screen: the person's own choice (`users.app_tabs`) where it still names screens they may open, otherwise
     * the standard ones. Pass the menu when it has already been worked out for this request (the layout does), so the rights are checked once.
     *
     * @param  list<array{section: string, items: list<array{key: string|null, label: string, icon: string, url: string|null, active: bool, soon: bool}>}>|null  $menu
     * @return list<array{key: string, label: string, icon: string, url: string, active: bool}>
     */
    public function tabs(User $user, ?Request $request = null, ?array $menu = null): array
    {
        $items = $this->openable($menu ?? $this->for($user, $request));
        $keys = $this->usable($user->app_tabs ?? [], $items);

        if ($keys === []) {
            $keys = $this->standardKeys($user, $items);
        }

        return $this->present($keys, $items);
    }

    /**
     * Keys as tabs: a short label where one is configured, otherwise the menu's own name.
     *
     * @param  list<string>  $keys  already passed through usable()
     * @param  array<string, array{key: string|null, label: string, icon: string, url: string|null, active: bool, soon: bool}>  $items
     * @return list<array{key: string, label: string, icon: string, url: string, active: bool}>
     */
    public function present(array $keys, array $items): array
    {
        $labels = (array) config('zenvanta.mobile_tabs.labels', []);

        return array_map(fn (string $key) => [
            'key' => $key,
            'label' => (string) ($labels[$key] ?? $items[$key]['label']),
            'icon' => $items[$key]['icon'],
            'url' => (string) $items[$key]['url'],
            'active' => $items[$key]['active'],
        ], $keys);
    }

    /**
     * The standard tabs: Home, then the screens of the first kit whose permission the person holds, topped up from the fill list — only screens of their menu.
     *
     * @param  array<string, array{key: string|null, label: string, icon: string, url: string|null, active: bool, soon: bool}>|null  $items
     * @return list<string>
     */
    public function standardKeys(User $user, ?array $items = null): array
    {
        $items ??= $this->openable($this->for($user));
        $config = (array) config('zenvanta.mobile_tabs', []);
        $wanted = ['dashboard'];

        foreach ((array) ($config['kits'] ?? []) as $kit) {
            if ($this->holds($user, $kit['when'])) {
                array_push($wanted, ...$kit['tabs']);

                break;
            }
        }

        array_push($wanted, ...(array) ($config['fill'] ?? []));

        return $this->usable($wanted, $items);
    }

    /**
     * What may be put on a tab: every screen of the person's menu, by section.
     *
     * @return list<array{section: string, items: array<string, string>}> key => label
     */
    public function choices(User $user): array
    {
        $out = [];

        foreach ($this->for($user) as $section) {
            $items = [];

            foreach ($section['items'] as $item) {
                if (! $item['soon'] && $item['key'] !== null) {
                    $items[$item['key']] = $item['label'];
                }
            }

            if ($items !== []) {
                $out[] = ['section' => $section['section'], 'items' => $items];
            }
        }

        return $out;
    }

    /**
     * Keeps the keys that name a screen the person may open — once each, in the order given, at most four. A key that is not a string is dropped
     * (the column is JSON: what is stored is never trusted to be what was written).
     *
     * @param  array<mixed>  $keys
     * @param  array<string, mixed>  $items  the person's openable menu items by key
     * @return list<string>
     */
    public function usable(array $keys, array $items): array
    {
        $out = [];

        foreach ($keys as $key) {
            if (is_string($key) && isset($items[$key]) && ! in_array($key, $out, true)) {
                $out[] = $key;
            }

            if (count($out) === self::TABS) {
                break;
            }
        }

        return $out;
    }

    /**
     * The person's menu as key => item, without the "soon" entries (they open nothing).
     *
     * @param  list<array{section: string, items: list<array{key: string|null, label: string, icon: string, url: string|null, active: bool, soon: bool}>}>  $menu
     * @return array<string, array{key: string|null, label: string, icon: string, url: string|null, active: bool, soon: bool}>
     */
    public function openable(array $menu): array
    {
        $items = [];

        foreach ($menu as $section) {
            foreach ($section['items'] as $item) {
                if (! $item['soon'] && $item['key'] !== null && ! isset($items[$item['key']])) {
                    $items[$item['key']] = $item;
                }
            }
        }

        return $items;
    }

    /** @param  string|list<string>|null  $can */
    private function allowed(User $user, string|array|null $can): bool
    {
        foreach ((array) $can as $permission) {
            if (! $this->holds($user, $permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the person holds a permission — the same answer as `$user->can()`, without asking the Gate 130 times a page.
     *
     * Every menu entry names a plain permission, and for a permission name the Gate's only answer is the permission package's own check
     * (there is no other before-callback and no ability of that name: SharedServiceProvider). Asking it item by item cost ~3 ms a check,
     * ~0.4 s for the menu on every page; the person's permission names are read once instead. A name that is not a registered permission
     * still goes to the Gate, so a future ability defined under such a name keeps working. `AppTabsTest` holds the two answers equal.
     */
    private function holds(User $user, string $permission): bool
    {
        $this->known ??= array_fill_keys(app(PermissionRegistrar::class)->getPermissions()->pluck('name')->all(), true);

        if (! isset($this->known[$permission])) {
            return $user->can($permission);
        }

        $held = $this->held[$user->getKey()] ??= array_fill_keys($user->getAllPermissions()->pluck('name')->all(), true);

        return isset($held[$permission]);
    }

    /** @param  array<string, mixed>  $item */
    private function active(Request $request, array $item): bool
    {
        $route = $request->route();

        if ($route === null) {
            return false;
        }

        $matches = $request->routeIs($item['route'].'*') || (isset($item['also']) && $request->routeIs($item['also']));

        foreach ((array) ($item['params'] ?? []) as $name => $value) {
            $matches = $matches && (string) $route->parameter($name) === (string) $value;
        }

        return $matches;
    }
}
