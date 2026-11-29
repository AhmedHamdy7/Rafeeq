<?php

namespace App\Livewire\Admin;

use App\Domains\Admin\Actions\ManageSafeStopAction;
use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Geo\Models\SafeStop;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.admin')]
class SafeStops extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    public ?string $editing = null;

    public bool $formOpen = false;

    public string $label = '';

    public string $labelAr = '';

    public string $lat = '';

    public string $lng = '';

    public string $placeId = '';

    public bool $active = true;

    public ?string $confirmingDelete = null;

    public function mount(): void
    {
        $this->authorizeTo();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function create(): void
    {
        $this->authorizeTo();
        $this->resetForm();
        $this->formOpen = true;
    }

    public function edit(string $id): void
    {
        $this->authorizeTo();

        $stop = SafeStop::query()->findOrFail($id);

        $this->resetValidation();
        $this->editing = (string) $stop->getKey();
        $this->label = (string) $stop->label;
        $this->labelAr = (string) $stop->label_ar;
        $this->lat = (string) (float) $stop->lat;
        $this->lng = (string) (float) $stop->lng;
        $this->placeId = (string) $stop->place_id;
        $this->active = (bool) $stop->active;
        $this->formOpen = true;
    }

    public function save(ManageSafeStopAction $action): void
    {
        $this->authorizeTo();

        $this->validate([
            'label' => ['required', 'string', 'min:2', 'max:120'],
            'labelAr' => ['nullable', 'string', 'max:120'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'placeId' => ['nullable', 'string', Rule::exists('places', 'id')],
            'active' => ['boolean'],
        ], attributes: [
            'label' => __('admin/safe_stops.label'),
            'labelAr' => __('admin/safe_stops.label_ar'),
            'lat' => __('admin/safe_stops.lat'),
            'lng' => __('admin/safe_stops.lng'),
            'placeId' => __('admin/safe_stops.place'),
        ]);

        $stop = $this->editing === null ? null : SafeStop::query()->findOrFail($this->editing);

        $action->save($this->admin(), $stop, [
            'label' => $this->label,
            'label_ar' => $this->labelAr,
            'lat' => (float) $this->lat,
            'lng' => (float) $this->lng,
            'place_id' => $this->placeId,
            'active' => $this->active,
        ]);

        session()->flash('status', __($stop === null ? 'admin/safe_stops.created' : 'admin/safe_stops.updated'));
        $this->resetForm();
    }

    public function confirmDelete(string $id): void
    {
        $this->authorizeTo();
        $this->confirmingDelete = $id;
    }

    public function delete(ManageSafeStopAction $action): void
    {
        $this->authorizeTo();

        if ($this->confirmingDelete === null) {
            return;
        }

        $action->delete($this->admin(), SafeStop::query()->findOrFail($this->confirmingDelete));

        $this->confirmingDelete = null;
        session()->flash('status', __('admin/safe_stops.deleted'));
    }

    public function cancel(): void
    {
        $this->resetForm();
        $this->confirmingDelete = null;
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $this->reset('editing', 'formOpen', 'label', 'labelAr', 'lat', 'lng', 'placeId');
        $this->active = true;
    }

    private function admin(): AdminUser
    {
        $admin = Auth::guard('admin')->user();

        abort_unless($admin instanceof AdminUser, 403);

        return $admin;
    }

    private function authorizeTo(): void
    {
        abort_unless($this->admin()->can(AdminPermission::SettingsManage->value) === true, 403);
    }

    public function render()
    {
        $term = trim($this->search);

        $stops = SafeStop::query()
            ->when($term !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('label', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('label_ar', 'like', '%'.addcslashes($term, '%_\\').'%')))
            ->with('place')
            ->orderBy('label')
            ->orderBy('id')
            ->paginate(25);

        return view('livewire.admin.safe-stops', ['stops' => $stops])
            ->title(__('admin/safe_stops.title'));
    }
}
