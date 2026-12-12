<?php

namespace App\Modules\Shared\Http\Livewire;

use App\Models\User;
use App\Modules\Shared\Services\NavigationMenu;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * "Phone tabs": the person chooses the four screens in the bar at the bottom of a phone or tablet screen (docs/pwa.md). Only screens of their own menu
 * can be chosen — checked here on save and again by NavigationMenu::tabs() every time the bar is drawn, so a right taken away later simply drops the tab.
 * It is the person's own display preference: nobody else's tabs can be changed here, and it is not an audited business record.
 */
#[Title('Phone tabs')]
class AppTabs extends Component
{
    /** @var list<string|null> one menu key per tab, '' (or null) for an empty tab: what the browser sends, checked on save */
    public array $picks = [];

    public function mount(NavigationMenu $menu): void
    {
        $this->picks = $this->padded(array_column($menu->tabs($this->me(), request()), 'key'));
    }

    public function save(NavigationMenu $menu): void
    {
        $this->resetErrorBag();
        $allowed = array_keys($menu->openable($menu->for($this->me())));

        $this->validate([
            'picks' => ['array', 'size:'.NavigationMenu::TABS],
            'picks.*' => ['nullable', 'string', Rule::in($allowed)],
        ], [
            'picks.*.in' => 'That screen is not on your menu.',
        ]);

        $keys = array_values(array_filter($this->picks, fn ($key) => is_string($key) && $key !== ''));

        if ($keys === []) {
            $this->addError('picks', 'Choose at least one screen, or go back to the standard tabs.');

            return;
        }

        if (count($keys) !== count(array_unique($keys))) {
            $this->addError('picks', 'A screen can be on one tab only.');

            return;
        }

        $this->me()->forceFill(['app_tabs' => $keys])->save();

        session()->flash('status', 'Your tabs are saved. They are at the bottom of the screen on a phone or tablet.');
        $this->redirectRoute('account.tabs', navigate: true);   // the bar is part of the layout: draw the page again so it shows the new tabs
    }

    public function useStandard(): void
    {
        $this->me()->forceFill(['app_tabs' => null])->save();

        session()->flash('status', 'You have the standard tabs again.');
        $this->redirectRoute('account.tabs', navigate: true);
    }

    public function render(NavigationMenu $menu): View
    {
        $me = $this->me();
        $items = $menu->openable($menu->for($me));
        $chosen = $menu->usable($this->picks, $items);

        return view('shared.app-tabs', [
            'choices' => $menu->choices($me),
            'preview' => $menu->present($chosen, $items),
            'standard' => $menu->present($menu->standardKeys($me, $items), $items),
            'ownChoice' => $menu->usable($me->app_tabs ?? [], $items) !== [],
        ]);
    }

    private function me(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function padded(array $keys): array
    {
        return array_slice(array_pad($keys, NavigationMenu::TABS, ''), 0, NavigationMenu::TABS);
    }
}
