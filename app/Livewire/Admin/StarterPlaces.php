<?php

namespace App\Livewire\Admin;

use App\Domains\Admin\Actions\ManageStarterPlaceAction;
use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Geo\Models\StarterPlace;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.admin')]
class StarterPlaces extends Component
{
    public ?string $editing = null;

    public bool $formOpen = false;

    public string $label = '';

    public string $labelAr = '';

    public string $areaLabel = '';

    public string $areaLabelAr = '';

    public string $lat = '';

    public string $lng = '';

    public string $sortOrder = '';

    public bool $active = true;

    public ?string $confirmingDelete = null;

    public function mount(): void
    {
        $this->authorizeTo();
    }

    public function create(): void
    {
        $this->authorizeTo();
        $this->resetForm();
        $this->sortOrder = (string) ((int) StarterPlace::query()->max('sort_order') + 1);
        $this->formOpen = true;
    }

    public function edit(string $id): void
    {
        $this->authorizeTo();

        $place = StarterPlace::query()->findOrFail($id);

        $this->resetValidation();
        $this->editing = (string) $place->getKey();
        $this->label = (string) $place->label;
        $this->labelAr = (string) $place->label_ar;
        $this->areaLabel = (string) $place->area_label;
        $this->areaLabelAr = (string) $place->area_label_ar;
        $this->lat = (string) (float) $place->lat;
        $this->lng = (string) (float) $place->lng;
        $this->sortOrder = (string) $place->sort_order;
        $this->active = (bool) $place->active;
        $this->formOpen = true;
    }

    public function save(ManageStarterPlaceAction $action): void
    {
        $this->authorizeTo();

        $this->validate([
            'label' => ['required', 'string', 'min:2', 'max:120'],
            'labelAr' => ['nullable', 'string', 'max:120'],
            'areaLabel' => ['nullable', 'string', 'max:80'],
            'areaLabelAr' => ['nullable', 'string', 'max:80'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'sortOrder' => ['required', 'integer', 'between:0,999'],
            'active' => ['boolean'],
        ], attributes: [
            'label' => __('admin/starter_places.label'),
            'labelAr' => __('admin/starter_places.label_ar'),
            'areaLabel' => __('admin/starter_places.area'),
            'areaLabelAr' => __('admin/starter_places.area_ar'),
            'lat' => __('admin/starter_places.lat'),
            'lng' => __('admin/starter_places.lng'),
            'sortOrder' => __('admin/starter_places.order'),
        ]);

        $place = $this->editing === null ? null : StarterPlace::query()->findOrFail($this->editing);

        $action->save($this->admin(), $place, [
            'label' => $this->label,
            'label_ar' => $this->labelAr,
            'area_label' => $this->areaLabel,
            'area_label_ar' => $this->areaLabelAr,
            'lat' => (float) $this->lat,
            'lng' => (float) $this->lng,
            'sort_order' => (int) $this->sortOrder,
            'active' => $this->active,
        ]);

        session()->flash('status', __($place === null ? 'admin/starter_places.created' : 'admin/starter_places.updated'));
        $this->resetForm();
    }

    public function confirmDelete(string $id): void
    {
        $this->authorizeTo();
        $this->confirmingDelete = $id;
    }

    public function delete(ManageStarterPlaceAction $action): void
    {
        $this->authorizeTo();

        if ($this->confirmingDelete === null) {
            return;
        }

        $action->delete($this->admin(), StarterPlace::query()->findOrFail($this->confirmingDelete));

        $this->confirmingDelete = null;
        session()->flash('status', __('admin/starter_places.deleted'));
    }

    public function cancel(): void
    {
        $this->resetForm();
        $this->confirmingDelete = null;
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $this->reset('editing', 'formOpen', 'label', 'labelAr', 'areaLabel', 'areaLabelAr', 'lat', 'lng', 'sortOrder');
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
        $places = StarterPlace::query()->orderBy('sort_order')->orderBy('id')->get();

        return view('livewire.admin.starter-places', ['places' => $places])
            ->title(__('admin/starter_places.title'));
    }
}
