<?php

namespace App\Livewire\Admin;

use App\Domains\Admin\Actions\ManageFeePaymentMethodAction;
use App\Domains\Admin\Enums\AdminPermission;
use App\Domains\Admin\Models\AdminUser;
use App\Domains\Payment\Models\FeePaymentMethod;
use App\Domains\Payment\Support\FeePaymentMethods;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.admin')]
class PaymentMethods extends Component
{
    public ?string $editing = null;

    public bool $formOpen = false;

    public string $key = '';

    public string $type = 'instapay';

    public string $label = '';

    public string $labelAr = '';

    public string $subtitle = '';

    public string $subtitleAr = '';

    public string $payTo = '';

    public string $openUrl = '';

    public string $ussdTemplate = '';

    public string $instructions = '';

    public string $instructionsAr = '';

    public string $logoUrl = '';

    public int $position = 1;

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
        $this->position = (int) FeePaymentMethod::query()->max('position') + 1;
        $this->formOpen = true;
    }

    public function edit(string $id): void
    {
        $this->authorizeTo();

        $method = FeePaymentMethod::query()->findOrFail($id);

        $this->resetValidation();
        $this->editing = (string) $method->getKey();
        $this->key = (string) $method->key;
        $this->type = (string) $method->type;
        $this->label = (string) $method->label;
        $this->labelAr = (string) $method->label_ar;
        $this->subtitle = (string) $method->subtitle;
        $this->subtitleAr = (string) $method->subtitle_ar;
        $this->payTo = (string) $method->pay_to;
        $this->openUrl = (string) $method->open_url;
        $this->ussdTemplate = (string) $method->ussd_template;
        $this->instructions = (string) $method->instructions;
        $this->instructionsAr = (string) $method->instructions_ar;
        $this->logoUrl = (string) $method->logo_url;
        $this->position = (int) $method->position;
        $this->active = (bool) $method->active;
        $this->formOpen = true;
    }

    public function save(ManageFeePaymentMethodAction $action): void
    {
        $this->authorizeTo();

        $this->validate([
            'key' => $this->editing === null
                ? ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/', Rule::unique('fee_payment_methods', 'key')]
                : ['nullable'],
            'type' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,29}$/'],
            'label' => ['required', 'string', 'min:2', 'max:80'],
            'labelAr' => ['nullable', 'string', 'max:80'],
            'subtitle' => ['nullable', 'string', 'max:120'],
            'subtitleAr' => ['nullable', 'string', 'max:120'],
            'payTo' => ['required', 'string', 'min:3', 'max:120'],
            'openUrl' => ['nullable', 'string', 'max:500', 'url:https', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! FeePaymentMethods::isAllowedOpenUrl($this->type, (string) $value)) {
                    $fail(__('admin/payment_methods.open_url_instapay'));
                }
            }],
            'ussdTemplate' => ['nullable', 'string', 'max:120', 'regex:/^[*#0-9{}A-Za-z]+$/'],
            'instructions' => ['nullable', 'string', 'max:500'],
            'instructionsAr' => ['nullable', 'string', 'max:500'],
            'logoUrl' => ['nullable', 'string', 'max:500', 'url:https'],
            'position' => ['required', 'integer', 'min:0', 'max:999'],
            'active' => ['boolean'],
        ], attributes: [
            'key' => __('admin/payment_methods.key'),
            'type' => __('admin/payment_methods.type'),
            'label' => __('admin/payment_methods.label'),
            'labelAr' => __('admin/payment_methods.label_ar'),
            'payTo' => __('admin/payment_methods.pay_to'),
            'openUrl' => __('admin/payment_methods.open_url'),
            'ussdTemplate' => __('admin/payment_methods.ussd'),
            'logoUrl' => __('admin/payment_methods.logo_url'),
            'position' => __('admin/payment_methods.position'),
        ]);

        $method = $this->editing === null ? null : FeePaymentMethod::query()->findOrFail($this->editing);

        $action->save($this->admin(), $method, [
            'key' => $this->key,
            'type' => $this->type,
            'label' => $this->label,
            'label_ar' => $this->labelAr,
            'subtitle' => $this->subtitle,
            'subtitle_ar' => $this->subtitleAr,
            'pay_to' => $this->payTo,
            'open_url' => $this->openUrl,
            'ussd_template' => $this->ussdTemplate,
            'instructions' => $this->instructions,
            'instructions_ar' => $this->instructionsAr,
            'logo_url' => $this->logoUrl,
            'position' => $this->position,
            'active' => $this->active,
        ]);

        session()->flash('status', __($method === null ? 'admin/payment_methods.created' : 'admin/payment_methods.updated'));
        $this->resetForm();
    }

    public function confirmDelete(string $id): void
    {
        $this->authorizeTo();
        $this->confirmingDelete = $id;
    }

    public function delete(ManageFeePaymentMethodAction $action): void
    {
        $this->authorizeTo();

        if ($this->confirmingDelete === null) {
            return;
        }

        $action->delete($this->admin(), FeePaymentMethod::query()->findOrFail($this->confirmingDelete));

        $this->confirmingDelete = null;
        session()->flash('status', __('admin/payment_methods.deleted'));
    }

    public function cancel(): void
    {
        $this->resetForm();
        $this->confirmingDelete = null;
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $this->reset('editing', 'formOpen', 'key', 'label', 'labelAr', 'subtitle', 'subtitleAr', 'payTo', 'openUrl', 'ussdTemplate', 'instructions', 'instructionsAr', 'logoUrl');
        $this->type = 'instapay';
        $this->position = 1;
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
        abort_unless($this->admin()->can(AdminPermission::DebtManage->value) === true, 403);
    }

    public function render()
    {
        return view('livewire.admin.payment-methods', [
            'methods' => FeePaymentMethod::query()->orderBy('position')->orderBy('key')->get(),
        ])->title(__('admin/payment_methods.title'));
    }
}
