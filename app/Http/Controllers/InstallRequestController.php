<?php

namespace App\Http\Controllers;

use App\Models\InstallerPlacement;
use App\Models\InstallerProfile;
use App\Models\InstallRequest;
use App\Models\Product;
use App\Models\User;
use App\Notifications\NewInstallRequestNotification;
use App\Rules\NoHtmlOrLinks;
use App\Rules\PhoneNotSpam;
use App\Services\InstallerLeads\InstallerLeadDispatcher;
use App\Services\Installers\ProductInstallerPlacements;
use App\Services\InstallRequestTelegramNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class InstallRequestController extends Controller
{
    /** «Монтаж под ключ» on a product card: the client chose the installer there. */
    public const PRODUCT_CARD_SOURCE = 'product_page';

    public function __construct(
        private InstallRequestTelegramNotifier $telegramNotifier,
        private ProductInstallerPlacements $placements,
        private InstallerLeadDispatcher $leads,
    ) {}

    public function create(Request $request)
    {
        $installer = null;

        if ($request->filled('installer')) {
            $installer = InstallerProfile::query()
                ->with('featuredWork')
                ->where('id', $request->integer('installer'))
                ->where('is_published', true)
                ->where('status', 'active')
                ->first();
        }

        $specializations = [
            'heating' => 'Системы отопления и котельные',
            'heatpump' => 'Монтаж теплового насоса',
            'radiators' => 'Монтаж радиаторов',
            'solid_fuel' => 'Монтаж твердотопливного котла',
            'pellet' => 'Монтаж пеллетного котла',
            'underfloor' => 'Монтаж тёплого пола',
            'fireplace' => 'Монтаж камина',
            'chimney' => 'Монтаж дымохода',
            'sauna' => 'Монтаж банной печи',
            'service' => 'Сервис',
            'commissioning' => 'Пусконаладка',
            'other' => 'Другое',
        ];

        $regions = [
            'Минск' => 'Минск',
            'Минская область' => 'Минская область',
            'Гомельская область' => 'Гомельская область',
            'Гродненская область' => 'Гродненская область',
            'Брестская область' => 'Брестская область',
            'Витебская область' => 'Витебская область',
            'Могилёвская область' => 'Могилёвская область',
        ];

        return view('pages.install-request', compact('installer', 'specializations', 'regions'));
    }

    public function store(Request $request)
    {
        if ($request->input('source') === self::PRODUCT_CARD_SOURCE) {
            return $this->storeFromProductCard($request);
        }

        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:100', new NoHtmlOrLinks],
            'customer_phone' => ['required', 'string', 'max:30', new PhoneNotSpam],
            'customer_email' => 'nullable|email|max:150',
            'product_id' => 'required_if:source,heat_pump_catalog|nullable|integer|exists:products,id',
            'city' => ['nullable', 'string', 'max:100', new NoHtmlOrLinks],
            'region' => 'nullable|string|max:100',
            'address' => ['nullable', 'string', 'max:255', new NoHtmlOrLinks],
            'specialization' => 'nullable|string|max:100',
            'description' => ['nullable', 'string', 'max:1000', new NoHtmlOrLinks],
            'property_area' => 'nullable|integer|min:10|max:10000',
            'heating_system' => 'nullable|in:underfloor,radiators,mixed,unknown',
            'flow_temperature' => 'nullable|in:up_to_45,46_to_60,61_to_75,unknown',
            'power_supply' => 'nullable|in:220,380,unknown',
            'needs_hot_water' => 'nullable|boolean',
            'preferred_date' => 'nullable|date',
            'budget' => 'nullable|numeric|min:0',
            'installer_profile_id' => 'nullable|integer',
            'source' => 'nullable|in:heat_pump_installation,heat_pump_catalog,fireplace_installation,product_engineering_calculation,pellet_burner_promo,pellet_burner_evo_promo,pellet_burner_hotta_promo',
        ], [
            'customer_name.required' => 'Укажите ваше имя.',
            'customer_phone.required' => 'Укажите номер телефона.',
            'email.email' => 'Введите корректный email.',
            'preferred_date.date' => 'Некорректная дата.',
            'budget.numeric' => 'Бюджет должен быть числом.',
        ]);

        // Проверяем монтажника отдельно (must be active + published)
        $installerProfileId = null;
        if (! empty($validated['installer_profile_id'])) {
            $exists = InstallerProfile::where('id', $validated['installer_profile_id'])
                ->where('is_published', true)
                ->where('status', 'active')
                ->exists();
            if ($exists) {
                $installerProfileId = $validated['installer_profile_id'];
            }
        }

        $landingSource = in_array(($validated['source'] ?? null), ['heat_pump_installation', 'heat_pump_catalog', 'fireplace_installation', 'product_engineering_calculation', 'pellet_burner_promo', 'pellet_burner_evo_promo', 'pellet_burner_hotta_promo'], true)
            ? $validated['source']
            : null;

        $projectDetails = in_array($landingSource, ['heat_pump_installation', 'heat_pump_catalog'], true)
            ? array_filter([
                'property_area' => $validated['property_area'] ?? null,
                'heating_system' => $validated['heating_system'] ?? null,
                'flow_temperature' => $validated['flow_temperature'] ?? null,
                'power_supply' => $validated['power_supply'] ?? null,
                'needs_hot_water' => array_key_exists('needs_hot_water', $validated)
                    ? (bool) $validated['needs_hot_water']
                    : null,
            ], fn ($value) => $value !== null && $value !== '')
            : null;

        $installRequest = InstallRequest::create([
            'customer_name' => $validated['customer_name'],
            'customer_phone' => $validated['customer_phone'],
            'customer_email' => $validated['customer_email'] ?? null,
            'product_id' => $validated['product_id'] ?? null,
            'city' => $validated['city'] ?? null,
            'region' => $validated['region'] ?? null,
            'address' => $validated['address'] ?? null,
            'specialization' => $validated['specialization'] ?? null,
            'description' => $validated['description'] ?? null,
            'project_details' => $projectDetails ?: null,
            'preferred_date' => $validated['preferred_date'] ?? null,
            'budget' => $validated['budget'] ?? null,
            'installer_profile_id' => $installerProfileId,
            'source' => $installerProfileId
                ? 'installer_profile'
                : ($landingSource ?: 'installers_page'),
            'status' => 'new',
        ]);

        User::where('role', 'admin')->each(
            fn (User $admin) => $admin->notify(new NewInstallRequestNotification($installRequest))
        );

        $this->telegramNotifier->send($installRequest);

        if (in_array($landingSource, ['heat_pump_installation', 'heat_pump_catalog'], true)) {
            return redirect()
                ->to(route('heat-pumps.installation').'#heat-pump-request')
                ->with('success', 'Заявка отправлена. Мы свяжемся с вами для уточнения деталей.')
                ->with('analytics_event', 'heat_pump_lead_success')
                ->with('analytics_parameters', [
                    'lead_type' => 'heat_pump_calculation',
                    'lead_source' => $landingSource,
                ]);
        }

        if ($landingSource === 'fireplace_installation') {
            return redirect()
                ->to(route('fireplaces.installation').'#fireplace-request')
                ->with('success', 'Заявка отправлена. Мы свяжемся с вами для уточнения деталей.')
                ->with('analytics_event', 'fireplace_lead_success')
                ->with('analytics_parameters', ['lead_type' => 'fireplace_calculation']);
        }

        if ($landingSource === 'product_engineering_calculation') {
            return back()
                ->with('success', 'Заявка на инженерный расчёт отправлена. Специалист свяжется с вами для уточнения задачи.')
                ->with('analytics_event', 'product_engineering_calculation_success')
                ->with('analytics_parameters', ['lead_type' => 'product_engineering_calculation']);
        }

        if ($landingSource === 'pellet_burner_promo') {
            return redirect()
                ->to(route('promotions.xo-ceramic-pro').'#xo-request')
                ->with('success', 'Заявка отправлена. Инженер свяжется с вами для проверки котла и комплектации.')
                ->with('analytics_event', 'pellet_burner_lead_success')
                ->with('analytics_parameters', ['lead_type' => 'pellet_burner_promo']);
        }

        if ($landingSource === 'pellet_burner_evo_promo') {
            return redirect()
                ->to(route('promotions.xo-evo-26').'#evo-request')
                ->with('success', 'Заявка отправлена. Инженер свяжется с вами для проверки совместимости и комплектации.')
                ->with('analytics_event', 'pellet_burner_evo_lead_success')
                ->with('analytics_parameters', ['lead_type' => 'pellet_burner_evo_promo']);
        }

        if ($landingSource === 'pellet_burner_hotta_promo') {
            return redirect()
                ->to(route('promotions.hotta-ceramik').'#hotta-request')
                ->with('success', 'Заявка отправлена. Инженер свяжется с вами для выбора комплекта и проверки котла.')
                ->with('analytics_event', 'pellet_burner_hotta_lead_success')
                ->with('analytics_parameters', ['lead_type' => 'pellet_burner_hotta_promo']);
        }

        return redirect()
            ->route('install-requests.create', $installerProfileId ? ['installer' => $installerProfileId] : [])
            ->with('success', 'Заявка отправлена. Мы свяжемся с вами для уточнения деталей.')
            ->with('analytics_event', 'install_request_success');
    }

    /**
     * A request from the product card «Монтаж под ключ». The chosen installer is checked again at submission:
     * still live, still offered for this product and the city the visitor chose. If not, nothing is created or
     * sent and the client chooses again. Otherwise exactly one request is made for that installer alone.
     */
    private function storeFromProductCard(Request $request)
    {
        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:100', new NoHtmlOrLinks],
            'customer_phone' => ['required', 'string', 'max:30', new PhoneNotSpam],
            'description' => ['nullable', 'string', 'max:1000', new NoHtmlOrLinks],
            'product_id' => 'required|integer',
            'installer_placement_id' => 'required|integer',
            'submission_id' => 'required|uuid',
        ], [
            'customer_name.required' => 'Укажите ваше имя.',
            'customer_phone.required' => 'Укажите номер телефона.',
        ]);

        $product = Product::query()->with('category')->find($validated['product_id']);
        $city = $this->placements->currentCity($request);
        $placement = $product
            ? $this->placements->forProduct($product, $city)->firstWhere('id', (int) $validated['installer_placement_id'])
            : null;
        if (! $placement instanceof InstallerPlacement) {
            return back()->withInput($request->except(['_token', '_hpf', 'cf-turnstile-response', 'submission_id']))
                ->withErrors(['installer_placement_id' => 'Этот монтажник сейчас недоступен для товара в вашем городе. Выберите исполнителя заново.'])
                ->with('installer_choice_reopen', true);
        }

        // One submission — one request: a double click or a resent form finds the same submission id.
        if (! Cache::add('install-request-submission:'.$validated['submission_id'], true, now()->addDay())) {
            return back()->with('success', 'Заявка уже отправлена. Исполнитель свяжется с вами.');
        }

        $profile = $placement->installerProfile;
        $installRequest = InstallRequest::create([
            'customer_name' => $validated['customer_name'],
            'customer_phone' => $validated['customer_phone'],
            'product_id' => $product->id,
            'city' => $city->name,
            'region' => $city->slug === 'minsk' ? 'Минск' : null,
            'specialization' => $this->placements->specializationForProduct($product),
            'description' => $validated['description'] ?? null,
            'project_details' => [
                'product_sku' => $product->sku,
                'product_name' => $product->name,
                'installer_name' => $profile->company_name ?: $profile->contact_name,
                'placement_is_advertisement' => (bool) $placement->is_advertisement,
            ],
            'installer_profile_id' => $profile->id,
            'installer_placement_id' => $placement->id,
            'source' => self::PRODUCT_CARD_SOURCE,
            'status' => 'new',
        ]);
        $placement->record(InstallerPlacement::EVENT_REQUEST, $product->id, $installRequest->id);

        User::where('role', 'admin')->each(
            fn (User $admin) => $admin->notify(new NewInstallRequestNotification($installRequest))
        );
        $this->telegramNotifier->send($installRequest);
        $this->leads->dispatchToChosen($installRequest);

        return back()
            ->with('success', 'Заявка отправлена исполнителю. Стоимость и состав работ он уточнит у вас.')
            ->with('analytics_event', 'product_installer_request_success')
            ->with('analytics_parameters', ['lead_type' => 'product_installer']);
    }
}
