<?php

namespace App\Http\Requests;

use App\Services\PayoutService;
use App\Services\PlatformSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;

class UpdatePlatformSettingsRequest extends FormRequest
{
    private const VALUE_RULES = [
        'revenue_split' => [
            'value' => ['required', 'array'],
            'value.default' => ['required', 'integer', 'between:0,100'],
            'value.by_creator_level' => ['required', 'array'],
            'value.by_creator_level.basic' => ['required', 'integer', 'between:0,100'],
            'value.by_creator_level.verified' => ['required', 'integer', 'between:0,100'],
            'value.by_creator_level.featured' => ['required', 'integer', 'between:0,100'],
        ],
        'coins.premium_usd_per_coin' => ['value' => ['required', 'numeric', 'min:0.000001', 'max:100']],
        'creator.coin_to_usd' => ['value' => ['bail', 'required', 'numeric', 'between:'.PayoutService::MIN_USD_PER_GEM.','.PayoutService::MAX_USD_PER_GEM]],
        'subs.premium_price_id' => ['value' => ['nullable', 'string', 'max:120', 'regex:/^price_[A-Za-z0-9_]+$/']],
        'subs.premium_plus_price_id' => ['value' => ['nullable', 'string', 'max:120', 'regex:/^price_[A-Za-z0-9_]+$/']],
        'subs.premium_price_usd' => ['value' => ['required', 'numeric', 'min:0.5', 'max:10000']],
        'subs.premium_plus_price_usd' => ['value' => ['required', 'numeric', 'min:0.5', 'max:10000']],
        'subs.premium_unlock_discount_pct' => ['value' => ['required', 'integer', 'between:0,100']],
        'subs.plus_monthly_coins' => ['value' => ['required', 'integer', 'between:0,200']],
        'rewards.daily_cap' => ['value' => ['required', 'integer', 'between:0,100000']],
        'rewards.ad_daily_cap' => ['value' => ['required', 'integer', 'between:0,100000']],
        'rewards.weekly_cap' => ['value' => ['required', 'integer', 'between:0,1000000']],
        'rewards.max_pct_per_unlock' => ['value' => ['required', 'integer', 'between:0,100']],
        'rewards.login_daily' => ['value' => ['required', 'integer', 'between:0,10000']],
        'rewards.book_complete' => ['value' => ['required', 'integer', 'between:0,10000']],
        'rewards.streak_7' => ['value' => ['required', 'integer', 'between:0,10000']],
        'rewards.per_ad' => ['value' => ['required', 'integer', 'between:0,10000']],
        'reading.min_seconds_per_chapter' => ['value' => ['required', 'integer', 'between:1,86400']],
        'reading.daily_valid_chapters' => ['value' => ['required', 'integer', 'between:1,10000']],
        'payouts.min_usd' => ['value' => ['required', 'numeric', 'min:0.01', 'max:1000000']],
        'payouts.fee_pct' => ['value' => ['required', 'numeric', 'between:0,100']],
        'payouts.max_per_week' => ['value' => ['required', 'integer', 'between:1,1000']],
        'payouts.hold_days' => ['value' => ['required', 'integer', 'between:0,3650']],
        'fund.subscription_pct' => ['value' => ['required', 'numeric', 'between:0,90']],
        'fund.hold_days' => ['value' => ['required', 'integer', 'between:7,180']],
        'fees.sales_vat_pct' => ['value' => ['required', 'numeric', 'between:0,50']],
        'fees.card_pct' => ['value' => ['required', 'numeric', 'between:0,30']],
        'fees.card_fixed_mxn' => ['value' => ['required', 'numeric', 'between:0,100']],
        'fees.fee_vat_pct' => ['value' => ['required', 'numeric', 'between:0,50']],
        'fees.billing_pct' => ['value' => ['required', 'numeric', 'between:0,30']],
        'ads.enabled' => ['value' => ['required', 'boolean']],
        'ads.dev_autoconfirm' => ['value' => ['required', 'boolean']],
        'pricing.chapter_max_price' => ['value' => ['required', 'integer', 'between:1,100000']],
        'pricing.chapter_recommended_min' => ['value' => ['required', 'integer', 'between:0,100000']],
        'pricing.chapter_recommended_max' => ['value' => ['required', 'integer', 'between:0,100000']],
        'unlocks.wait_enabled' => ['value' => ['required', 'boolean']],
        'unlocks.wait_hours' => ['value' => ['required', 'integer', 'between:1,87600']],
        'payouts.currency' => ['value' => ['required', 'string', 'in:usd,mxn']],
        'payouts.usd_exchange_rate' => ['value' => ['bail', 'nullable', 'numeric', 'between:'.PayoutService::MIN_MXN_PER_USD.','.PayoutService::MAX_MXN_PER_USD]],
        'payouts.connect_country' => ['value' => ['required', 'string', 'regex:/^[A-Z]{2}$/']],
        'payouts.auto_enabled' => ['value' => ['required', 'boolean']],
        'payouts.auto_day' => ['value' => ['required', 'integer', 'between:1,28']],
        'pricing.work_min_price' => ['value' => ['required', 'integer', 'between:1,100000']],
        'pricing.work_max_price' => ['value' => ['required', 'integer', 'between:1,100000']],
        'pricing.work_recommended_min' => ['value' => ['required', 'integer', 'between:0,100000']],
        'pricing.work_recommended_max' => ['value' => ['required', 'integer', 'between:0,100000']],
    ];

    private const RATE_RANGE_MESSAGE = 'El tipo de cambio debe estar entre '.PayoutService::MIN_MXN_PER_USD.' y '
        .PayoutService::MAX_MXN_PER_USD.' pesos por dólar. Revisa que no le sobre ni le falte un dígito.';

    private const GEM_RANGE_MESSAGE = 'El valor de la CharGema debe estar entre '.PayoutService::MIN_USD_PER_GEM.' y '
        .PayoutService::MAX_USD_PER_GEM.' dólares. Revisa que no le sobre ni le falte un cero.';

    private const VALUE_MESSAGES = [
        'payouts.usd_exchange_rate' => [
            'value.numeric' => 'Escribe el tipo de cambio como número, con punto decimal (por ejemplo 17.5).',
            'value.between' => self::RATE_RANGE_MESSAGE,
        ],
        'creator.coin_to_usd' => [
            'value.required' => 'Escribe el valor de la CharGema en dólares (por ejemplo 0.01).',
            'value.numeric' => 'Escribe el valor de la CharGema como número, con punto decimal (por ejemplo 0.01).',
            'value.between' => self::GEM_RANGE_MESSAGE,
        ],
    ];

    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('super_admin');
    }

    public function rules(): array
    {
        return [
            'settings' => ['required', 'array', 'min:1', 'max:40'],
        ];
    }

    public function after(): array
    {
        return [function ($validator): void {
            $settings = $this->input('settings', []);
            if (! is_array($settings)) {
                return;
            }

            foreach ($settings as $key => $value) {
                if (! is_string($key)
                    || ! array_key_exists($key, PlatformSettings::DEFAULTS)
                    || ! array_key_exists($key, self::VALUE_RULES)) {
                    $validator->errors()->add('settings', 'La solicitud contiene un parámetro desconocido.');

                    continue;
                }

                $valueValidator = Validator::make(['value' => $value], self::VALUE_RULES[$key], self::VALUE_MESSAGES[$key] ?? []);
                foreach ($valueValidator->errors()->all() as $message) {
                    $validator->errors()->add("settings.{$key}", $message);
                }
            }

            $candidate = array_merge(PlatformSettings::all(), $settings);
            if ((int) $candidate['pricing.chapter_recommended_min'] > (int) $candidate['pricing.chapter_recommended_max']) {
                $validator->errors()->add(
                    'settings.pricing.chapter_recommended_min',
                    'El precio recomendado mínimo no puede superar el máximo.',
                );
            }
            if ((int) $candidate['pricing.chapter_recommended_max'] > (int) $candidate['pricing.chapter_max_price']) {
                $validator->errors()->add(
                    'settings.pricing.chapter_recommended_max',
                    'El precio recomendado no puede superar el límite por capítulo.',
                );
            }
            if ((int) $candidate['pricing.work_min_price'] > (int) $candidate['pricing.work_max_price']) {
                $validator->errors()->add(
                    'settings.pricing.work_min_price',
                    'El precio mínimo de una obra completa no puede superar el máximo.',
                );
            }
            if ((int) $candidate['pricing.work_recommended_min'] > (int) $candidate['pricing.work_recommended_max']
                || (int) $candidate['pricing.work_recommended_max'] > (int) $candidate['pricing.work_max_price']) {
                $validator->errors()->add(
                    'settings.pricing.work_recommended_min',
                    'El rango recomendado de una obra completa debe quedar dentro del precio máximo.',
                );
            }
            $touchesSettlement = array_key_exists('payouts.currency', $settings)
                || array_key_exists('payouts.usd_exchange_rate', $settings);
            if ($touchesSettlement
                && ($candidate['payouts.currency'] ?? 'usd') !== 'usd'
                && ! $validator->errors()->has('settings.payouts.usd_exchange_rate')) {
                $rate = (float) ($candidate['payouts.usd_exchange_rate'] ?? 0);
                if ($rate <= 0) {
                    $validator->errors()->add(
                        'settings.payouts.usd_exchange_rate',
                        'Indica el tipo de cambio para pagar en una moneda distinta al dólar.',
                    );
                } elseif ($rate < PayoutService::MIN_MXN_PER_USD || $rate > PayoutService::MAX_MXN_PER_USD) {
                    $validator->errors()->add('settings.payouts.usd_exchange_rate', self::RATE_RANGE_MESSAGE);
                }
            }
        }];
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        return $this->validated('settings');
    }
}
