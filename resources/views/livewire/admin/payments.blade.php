{{--
    PAYMENTS (I, K, P money appeals). The InstaPay transfers members say they sent, oldest
    first: confirm when the money is in the statement, refuse with a reason when it is not.
    Then the money appeals, then a coupon for the harmed side of a collected fee, and a
    credit by hand. Amounts are EGP with two decimals; digits stay Western in Arabic.
--}}
<div>
    <x-admin.page-head :title="__('admin.payments.title')" :sub="trans_choice('admin.payments.pending_count', $pending->total(), ['count' => $pending->total()])" />

    @if (session('status'))
        <p class="ad-flash" role="status"><x-admin.icon name="check" />{{ session('status') }}</p>
    @endif

    <div class="ad-seg" role="group" style="margin-block-end:12px">
        <button type="button" wire:click="$set('view', 'queue')" aria-pressed="{{ $view === 'queue' ? 'true' : 'false' }}">{{ __('admin/payments.views.queue') }}</button>
        <button type="button" wire:click="$set('view', 'history')" aria-pressed="{{ $view === 'history' ? 'true' : 'false' }}">{{ __('admin/payments.views.history') }}</button>
    </div>

    @if ($view === 'history')
        {{-- ─────────── History (I04): confirmed and refused, newest decision first ─────────── --}}
        <x-admin.card flush>
            @if ($history->isEmpty())
                <x-admin.state kind="empty" :title="__('admin/payments.no_history')" />
            @else
                <div class="ad-table-wrap"><table class="ad-table ad-table--cards">
                    <thead><tr>
                        <th>{{ __('admin.payments.member') }}</th>
                        <th class="ad-end">{{ __('admin.payments.amount') }}</th>
                        <th>{{ __('admin.payments.reference') }}</th>
                        <th>{{ __('admin/payments.result') }}</th>
                        <th>{{ __('admin/payments.decided_by') }}</th>
                        <th>{{ __('admin/payments.decided_at') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($history as $payment)
                        <tr wire:key="ph-{{ $payment->id }}">
                            <td data-label="{{ __('admin.payments.member') }}"><bdi>{{ $payment->user?->full_name ?? '—' }}</bdi> <span class="ad-chip ad-chip--plain">{{ __('admin.payments.side_'.$payment->side->value) }}</span></td>
                            <td data-label="{{ __('admin.payments.amount') }}" class="ad-end ad-num">EGP {{ number_format($payment->amount_piastres / 100, 2) }}</td>
                            <td data-label="{{ __('admin.payments.reference') }}"><span class="ad-mono">{{ $payment->payment_method_id }} · {{ $payment->reference ?? '—' }}</span></td>
                            <td data-label="{{ __('admin/payments.result') }}">
                                <span @class(['ad-chip', 'ad-chip--ok' => $payment->status->value === 'confirmed', 'ad-chip--bad' => $payment->status->value === 'rejected'])>{{ __('admin/payments.results.'.$payment->status->value) }}</span>
                                @if ($payment->decision_note)<div class="ad-muted" style="font-size:12px" dir="auto">{{ \Illuminate\Support\Str::limit($payment->decision_note, 80) }}</div>@endif
                            </td>
                            <td data-label="{{ __('admin/payments.decided_by') }}">{{ $payment->decidedBy?->name ?? '—' }}</td>
                            <td data-label="{{ __('admin/payments.decided_at') }}" class="ad-num ad-muted">{{ $payment->decided_at?->timezone('Africa/Cairo')->format('j M Y H:i') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <x-rq-pager :page="$history" />
            @endif
        </x-admin.card>
    @else
    {{-- ─────────── Transfers to confirm (I) ─────────── --}}
    <x-admin.card flush>
        @if ($pending->isEmpty())
            <x-admin.state kind="empty" :title="__('admin.payments.none_pending')" />
        @else
            <div class="ad-table-wrap">
                <table class="ad-table ad-table--cards">
                    <thead>
                    <tr>
                        <th>{{ __('admin.payments.member') }}</th>
                        <th class="ad-end">{{ __('admin.payments.amount') }}</th>
                        <th>{{ __('admin.payments.reference') }}</th>
                        <th class="ad-end">{{ __('admin/payments.owes') }}</th>
                        <th>{{ __('admin/payments.sent_at') }}</th>
                        <th><span class="ad-sr">{{ __('admin/payments.actions') }}</span></th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($pending as $payment)
                        <tr wire:key="payment-{{ $payment->id }}">
                            <td data-label="{{ __('admin.payments.member') }}">
                                <strong><bdi>{{ $payment->user?->public_first_name ?? '—' }}</bdi></strong>
                                <span class="ad-chip ad-chip--plain">{{ __('admin.payments.side_'.$payment->side->value) }}</span>
                                @if ($payment->receipt_path !== null)
                                    <span class="ad-chip ad-chip--info ad-chip--plain">{{ __('admin.payments.has_receipt') }}</span>
                                @endif
                            </td>
                            <td data-label="{{ __('admin.payments.amount') }}" class="ad-end ad-num" style="font-weight:700">
                                {{ __('admin.payments.sent', ['amount' => number_format($payment->amount_piastres / 100, 2)]) }}
                            </td>
                            <td data-label="{{ __('admin.payments.reference') }}"><span class="ad-mono"><bdi>{{ $payment->payment_method_id }} · {{ $payment->reference ?? '—' }}</bdi></span></td>
                            <td data-label="{{ __('admin/payments.owes') }}" class="ad-end ad-num ad-muted">
                                {{ __('admin.payments.owes', ['amount' => number_format(($owed[$payment->id] ?? 0) / 100, 2)]) }}
                            </td>
                            <td data-label="{{ __('admin/payments.sent_at') }}" class="ad-muted ad-num">{{ $payment->created_at->timezone('Africa/Cairo')->format('Y-m-d H:i') }}</td>
                            <td class="ad-end">
                                @if ($mayAct && $refusing !== $payment->id)
                                    <div class="ad-row" style="justify-content:flex-end;gap:6px;flex-wrap:nowrap">
                                        <button type="button" class="ad-btn ad-btn--sm ad-btn--primary" wire:click="confirm('{{ $payment->id }}')" wire:loading.attr="disabled">{{ __('admin.payments.confirm') }}</button>
                                        <button type="button" class="ad-btn ad-btn--sm ad-btn--dangerline" wire:click="openRefuse('{{ $payment->id }}')">{{ __('admin.payments.refuse') }}</button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                        @if ($mayAct && $refusing === $payment->id)
                            <tr class="ad-row-detail" wire:key="payment-refuse-{{ $payment->id }}">
                                <td colspan="6">
                                    <form wire:submit="refuse('{{ $payment->id }}')">
                                        <div class="ad-grid ad-grid--2">
                                            <div class="ad-field">
                                                <label class="ad-label" for="refuse-reason">{{ __('admin.payments.reason') }}</label>
                                                <select id="refuse-reason" class="ad-input" wire:model.live="reasonCode" required>
                                                    <option value="">—</option>
                                                    @foreach (\App\Domains\Payment\Enums\DebtPaymentRejectReason::cases() as $reason)
                                                        <option value="{{ $reason->value }}">{{ __('admin.payments.reasons.'.$reason->value) }}</option>
                                                    @endforeach
                                                </select>
                                                @error('reasonCode') <span class="ad-error">{{ $message }}</span> @enderror
                                            </div>
                                            @if ($reasonCode === 'amount_short')
                                                <div class="ad-field">
                                                    <label class="ad-label" for="refuse-received">{{ __('admin.payments.received') }}</label>
                                                    <input id="refuse-received" class="ad-input ad-num" dir="ltr" inputmode="decimal" wire:model="receivedEgp">
                                                    <span class="ad-hint">{{ __('admin.payments.received_hint') }}</span>
                                                    @error('receivedEgp') <span class="ad-error">{{ $message }}</span> @enderror
                                                </div>
                                            @endif
                                        </div>
                                        <div class="ad-field">
                                            <textarea class="ad-textarea" wire:model="note" rows="2"
                                                      aria-label="{{ __('admin.payments.note_placeholder') }}"
                                                      placeholder="{{ __('admin.payments.note_placeholder') }}"></textarea>
                                            @error('note') <span class="ad-error">{{ $message }}</span> @enderror
                                        </div>
                                        <div class="ad-row">
                                            <button type="submit" class="ad-btn ad-btn--danger" wire:loading.attr="disabled">{{ __('admin.payments.refuse') }}</button>
                                            <button type="button" class="ad-btn" wire:click="$set('refusing', null)">{{ __('admin.queue.cancel') }}</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-admin.card>

    <x-rq-pager :page="$pending" />

    {{-- ─────────── Money appeals ─────────── --}}
    <div class="ad-section-label">{{ __('admin.payments.appeals_title') }}</div>
    <div class="ad-stack">
        @if ($appeals->isEmpty() && $driverAppeals->isEmpty())
            <x-admin.card flush><x-admin.state kind="empty" :title="__('admin.payments.no_appeals')" /></x-admin.card>
        @endif

        @foreach ($appeals as $appeal)
            <x-admin.card flush wire:key="appeal-{{ $appeal->id }}">
                <div class="ad-card__body">
                    <div style="font-weight:700">
                        <bdi>{{ $appeal->user?->public_first_name ?? '—' }}</bdi>
                        · {{ __('admin.payments.kind_'.$appeal->kind->value) }}
                        · <span class="ad-num">{{ $appeal->occurred_on->toDateString() }}</span>
                    </div>
                    <div class="ad-muted" style="font-size:12.5px">{{ __('admin.payments.appeal_fee', ['amount' => number_format($appeal->fee_piastres / 100, 2), 'status' => $appeal->fee_status->value]) }}</div>
                    <p style="margin:8px 0 0;white-space:pre-line" dir="auto">{{ $appeal->dispute_reason }}</p>
                    @if ($mayAct)
                        @if ($deciding === $appeal->id)
                            <div class="ad-confirm">
                                <div class="ad-field">
                                    <textarea class="ad-textarea" wire:model="appealNote" rows="2" required
                                              aria-label="{{ __('admin.payments.note_placeholder') }}"
                                              placeholder="{{ __('admin.payments.note_placeholder') }}"></textarea>
                                    @error('appealNote') <span class="ad-error">{{ $message }}</span> @enderror
                                </div>
                                <div class="ad-row">
                                    <button type="button" class="ad-btn ad-btn--primary" wire:click="decideAppeal('{{ $appeal->id }}', true)">{{ __('admin.payments.overturn') }}</button>
                                    <button type="button" class="ad-btn" wire:click="decideAppeal('{{ $appeal->id }}', false)">{{ __('admin.payments.uphold') }}</button>
                                    <button type="button" class="ad-btn ad-btn--quiet" wire:click="$set('deciding', null)">{{ __('admin.queue.cancel') }}</button>
                                </div>
                            </div>
                        @else
                            <div class="ad-row" style="margin-block-start:12px">
                                <button type="button" class="ad-btn ad-btn--sm" wire:click="openAppeal('{{ $appeal->id }}')">{{ __('admin.payments.decide') }}</button>
                            </div>
                        @endif
                    @endif
                </div>
            </x-admin.card>
        @endforeach

        @foreach ($driverAppeals as $appeal)
            <x-admin.card flush wire:key="driver-appeal-{{ $appeal->id }}">
                <div class="ad-card__body">
                    <div style="font-weight:700">
                        <bdi>{{ $appeal->user?->public_first_name ?? '—' }}</bdi>
                        · {{ __('admin.payments.side_driver') }}
                        · <span class="ad-code"><bdi>{{ $appeal->debtEntry?->reason_code }}</bdi></span>
                    </div>
                    <div class="ad-muted" style="font-size:12.5px">{{ __('admin.payments.appeal_fee', ['amount' => number_format(($appeal->debtEntry?->amount_piastres ?? 0) / 100, 2), 'status' => 'charged']) }}</div>
                    <p style="margin:8px 0 0;white-space:pre-line" dir="auto">{{ $appeal->reason }}</p>
                    @if ($mayAct)
                        @if ($deciding === $appeal->id)
                            <div class="ad-confirm">
                                <div class="ad-field">
                                    <textarea class="ad-textarea" wire:model="appealNote" rows="2" required
                                              aria-label="{{ __('admin.payments.note_placeholder') }}"
                                              placeholder="{{ __('admin.payments.note_placeholder') }}"></textarea>
                                    @error('appealNote') <span class="ad-error">{{ $message }}</span> @enderror
                                </div>
                                <div class="ad-row">
                                    <button type="button" class="ad-btn ad-btn--primary" wire:click="decideDriverAppeal('{{ $appeal->id }}', true)">{{ __('admin.payments.overturn') }}</button>
                                    <button type="button" class="ad-btn" wire:click="decideDriverAppeal('{{ $appeal->id }}', false)">{{ __('admin.payments.uphold') }}</button>
                                    <button type="button" class="ad-btn ad-btn--quiet" wire:click="$set('deciding', null)">{{ __('admin.queue.cancel') }}</button>
                                </div>
                            </div>
                        @else
                            <div class="ad-row" style="margin-block-start:12px">
                                <button type="button" class="ad-btn ad-btn--sm" wire:click="openAppeal('{{ $appeal->id }}')">{{ __('admin.payments.decide') }}</button>
                            </div>
                        @endif
                    @endif
                </div>
            </x-admin.card>
        @endforeach
    </div>

    <div class="ad-section-label">{{ __('admin.payments.disputes_title') }}</div>
    <div class="ad-stack">
        @if ($disputes->isEmpty())
            <x-admin.card flush><x-admin.state kind="empty" :title="__('admin.payments.no_disputes')" /></x-admin.card>
        @endif

        @foreach ($disputes as $dispute)
            <x-admin.card flush wire:key="dispute-{{ $dispute->booking_id }}">
                <div class="ad-card__body">
                    <div style="font-weight:700">
                        <bdi>{{ $dispute->booking?->passenger?->public_first_name ?? '—' }}</bdi>
                        · {{ __('admin.payments.kind_no_show') }}
                        · <span class="ad-num">{{ $dispute->booking?->scheduledTrip?->trip_date?->toDateString() }}</span>
                    </div>
                    <div class="ad-muted" style="font-size:12.5px">{{ __('admin.payments.dispute_marked', ['at' => $dispute->confirmed_at?->toDayDateTimeString() ?? '—', 'gps' => $dispute->gps_confidence === null ? '—' : $dispute->gps_confidence]) }}</div>
                    <p style="margin:8px 0 0;white-space:pre-line" dir="auto">{{ trans()->has('admin.payments.dispute_reasons.'.$dispute->dispute_reason) ? __('admin.payments.dispute_reasons.'.$dispute->dispute_reason) : $dispute->dispute_reason }}@if ($dispute->dispute_passenger_note) — {{ $dispute->dispute_passenger_note }}@endif</p>
                    @if ($mayAct)
                        @if ($deciding === $dispute->booking_id)
                            <div class="ad-confirm">
                                <div class="ad-field">
                                    <textarea class="ad-textarea" wire:model="appealNote" rows="2" required
                                              aria-label="{{ __('admin.payments.note_placeholder') }}"
                                              placeholder="{{ __('admin.payments.note_placeholder') }}"></textarea>
                                    @error('appealNote') <span class="ad-error">{{ $message }}</span> @enderror
                                </div>
                                <div class="ad-field">
                                    <textarea class="ad-textarea" wire:model="memberNote" rows="2"
                                              aria-label="{{ __('admin.payments.member_note_placeholder') }}"
                                              placeholder="{{ __('admin.payments.member_note_placeholder') }}"></textarea>
                                    @error('memberNote') <span class="ad-error">{{ $message }}</span> @enderror
                                </div>
                                <div class="ad-row">
                                    <button type="button" class="ad-btn ad-btn--primary" wire:click="decideDispute('{{ $dispute->booking_id }}', 'overturned')">{{ __('admin.payments.dispute_overturn') }}</button>
                                    <button type="button" class="ad-btn" wire:click="decideDispute('{{ $dispute->booking_id }}', 'upheld')">{{ __('admin.payments.dispute_uphold') }}</button>
                                    <button type="button" class="ad-btn ad-btn--quiet" wire:click="$set('deciding', null)">{{ __('admin.queue.cancel') }}</button>
                                </div>
                            </div>
                        @else
                            <div class="ad-row" style="margin-block-start:12px">
                                <button type="button" class="ad-btn ad-btn--sm" wire:click="openAppeal('{{ $dispute->booking_id }}')">{{ __('admin.payments.decide') }}</button>
                            </div>
                        @endif
                    @endif
                </div>
            </x-admin.card>
        @endforeach
    </div>

    <div class="ad-section-label">{{ __('admin.payments.unpaid_title') }}</div>
    <div class="ad-stack">
        @if ($unpaid->isEmpty())
            <x-admin.card flush><x-admin.state kind="empty" :title="__('admin.payments.no_unpaid')" /></x-admin.card>
        @endif

        @foreach ($unpaid as $ride)
            <x-admin.card flush wire:key="unpaid-{{ $ride->id }}">
                <div class="ad-card__body">
                    <div style="font-weight:700">
                        <bdi>{{ $ride->passenger?->public_first_name ?? '—' }}</bdi>
                        · <bdi>{{ $ride->driver?->public_first_name ?? '—' }}</bdi>
                        · <span class="ad-num">{{ $ride->booking?->scheduledTrip?->trip_date?->toDateString() }}</span>
                        · <span class="ad-num">EGP {{ number_format($ride->amount_piastres / 100, 2) }}</span>
                    </div>
                    <div class="ad-muted" style="font-size:12.5px">{{ __('admin.payments.unpaid_answer_by', ['at' => $ride->answer_by?->toDayDateTimeString() ?? '—']) }}</div>
                    <p style="margin:8px 0 0;white-space:pre-line" dir="auto">{{ $ride->dispute_note }}</p>
                    @if ($mayAct)
                        <div class="ad-row" style="margin-block-start:12px">
                            <button type="button" class="ad-btn ad-btn--primary ad-btn--sm" wire:click="decideUnpaid('{{ $ride->id }}', true)">{{ __('admin.payments.unpaid_overturn') }}</button>
                            <button type="button" class="ad-btn ad-btn--sm" wire:click="decideUnpaid('{{ $ride->id }}', false)">{{ __('admin.payments.unpaid_uphold') }}</button>
                        </div>
                    @endif
                </div>
            </x-admin.card>
        @endforeach
    </div>

    @if ($mayAct)
        <div class="ad-grid ad-grid--2" style="align-items:start;margin-block-start:20px">
            {{-- ─────────── Coupon (K) ─────────── --}}
            <x-admin.card :title="__('admin.payments.coupon_title')" bar>
                <p class="ad-hint" style="margin:0 0 12px">{{ __('admin.payments.coupon_help') }}</p>
                <form wire:submit="issueCoupon">
                    <div class="ad-field">
                        <label class="ad-label" for="coupon-fee">{{ __('admin.payments.fee_line') }}</label>
                        <input id="coupon-fee" class="ad-input ad-mono" dir="ltr" wire:model="couponFeeLine" required>
                        @error('couponFeeLine') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-field">
                        <textarea class="ad-textarea" wire:model="couponNote" rows="2" required
                                  aria-label="{{ __('admin.payments.note_placeholder') }}"
                                  placeholder="{{ __('admin.payments.note_placeholder') }}"></textarea>
                        @error('couponNote') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <button type="submit" class="ad-btn ad-btn--primary" wire:loading.attr="disabled">{{ __('admin.payments.issue_coupon') }}</button>
                </form>
            </x-admin.card>

            {{-- ─────────── Credit by hand ─────────── --}}
            <x-admin.card :title="__('admin.payments.credit_title')" bar>
                <form wire:submit="credit">
                    <div class="ad-field">
                        <label class="ad-label" for="credit-user">{{ __('admin.payments.member') }}</label>
                        <input id="credit-user" class="ad-input ad-mono" dir="ltr" wire:model="creditUser" required>
                        @error('creditUser') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <div class="ad-fields-inline">
                        <div class="ad-field">
                            <label class="ad-label" for="credit-side">{{ __('admin.payments.side') }}</label>
                            <select id="credit-side" class="ad-select" wire:model="creditSide">
                                <option value="driver">{{ __('admin.payments.side_driver') }}</option>
                                <option value="passenger">{{ __('admin.payments.side_passenger') }}</option>
                            </select>
                        </div>
                        <div class="ad-field">
                            <label class="ad-label" for="credit-amount">{{ __('admin.payments.amount') }}</label>
                            <input id="credit-amount" type="number" min="1" class="ad-input" wire:model="creditPiastres" required>
                            @error('creditPiastres') <span class="ad-error">{{ $message }}</span> @enderror
                        </div>
                    </div>
                    <div class="ad-field">
                        <textarea class="ad-textarea" wire:model="creditNote" rows="2" required
                                  aria-label="{{ __('admin.payments.note_placeholder') }}"
                                  placeholder="{{ __('admin.payments.note_placeholder') }}"></textarea>
                        @error('creditNote') <span class="ad-error">{{ $message }}</span> @enderror
                    </div>
                    <button type="submit" class="ad-btn ad-btn--primary" wire:loading.attr="disabled">{{ __('admin.payments.credit') }}</button>
                </form>
            </x-admin.card>
        </div>
    @endif
    @endif
</div>
