<?php

namespace App\Support;

use App\Models\Attribute;
use App\Models\B2bOrder;
use App\Models\Banner;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\ContactRequest;
use App\Models\Coupon;
use App\Models\CrmContact;
use App\Models\CrmCounterparty;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\EmailSubscriber;
use App\Models\Faq;
use App\Models\InstallerApplication;
use App\Models\InstallerPlacement;
use App\Models\InstallerProfile;
use App\Models\InstallRequest;
use App\Models\IntegrationCategory;
use App\Models\IntegrationExchangeRun;
use App\Models\IntegrationIssue;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\MarketPriceCollectionRun;
use App\Models\MarketPriceObservation;
use App\Models\MarketPriceSource;
use App\Models\MarketResearchReport;
use App\Models\Order;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductAccessory;
use App\Models\PublicAiSelectionRun;
use App\Models\Redirect;
use App\Models\Review;
use App\Models\Supplier;
use App\Models\SupplierApplication;
use App\Models\SupplierSync;
use App\Models\SupplierSyncRun;
use App\Models\TelephonyCall;
use App\Models\TelephonyConnection;
use App\Models\TelephonyEmployee;
use App\Models\User;
use App\Services\Orders\OrderManagerAccess;
use Illuminate\Database\Eloquent\Model;

final class AdminRoleAccess
{
    /**
     * Models exposed through the administrator panel. A manager is denied by
     * default and receives only the explicitly listed operational abilities.
     *
     * @var array<class-string<Model>, list<string>>
     */
    private const MANAGER_ABILITIES = [
        CommercialDocument::class => ['viewAny', 'view', 'create', 'update', 'delete'],
        Order::class => ['viewAny', 'view', 'update'],
        B2bOrder::class => ['viewAny', 'view', 'update'],
        ContactRequest::class => ['viewAny', 'view', 'update'],
        CrmCounterparty::class => ['viewAny', 'view', 'create', 'update'],
        CrmContact::class => ['viewAny', 'view', 'create', 'update'],
        CrmMailThread::class => ['viewAny', 'view', 'update'],
        CrmMailMessage::class => ['viewAny', 'view', 'create', 'update'],
        InstallRequest::class => ['viewAny', 'view', 'update'],
        Review::class => ['viewAny', 'view', 'update'],
        MarketPriceObservation::class => ['viewAny', 'view'],
        MarketPriceCollectionRun::class => ['viewAny', 'view'],
        MarketResearchReport::class => ['viewAny', 'view'],
        Product::class => ['viewAny', 'view'],
        ProductAccessory::class => ['viewAny', 'view'],
        PublicAiSelectionRun::class => ['viewAny', 'view'],
        Supplier::class => ['viewAny', 'view'],
        SupplierSyncRun::class => ['viewAny', 'view'],
        TelephonyCall::class => ['viewAny', 'view', 'update'],
        TelephonyEmployee::class => ['viewAny', 'view'],
    ];

    /** @var list<class-string<Model>> */
    private const ADMIN_PANEL_MODELS = [
        Attribute::class,
        Banner::class,
        BlogCategory::class,
        BlogPost::class,
        Brand::class,
        Category::class,
        ContactRequest::class,
        Coupon::class,
        CommercialDocument::class,
        CrmCounterparty::class,
        CrmContact::class,
        CrmMailbox::class,
        CrmMailThread::class,
        CrmMailMessage::class,
        EmailSubscriber::class,
        Faq::class,
        InstallerApplication::class,
        InstallerPlacement::class,
        InstallerProfile::class,
        InstallRequest::class,
        IntegrationCategory::class,
        IntegrationExchangeRun::class,
        IntegrationIssue::class,
        IntegrationProduct::class,
        IntegrationSource::class,
        MarketPriceObservation::class,
        MarketPriceCollectionRun::class,
        MarketPriceSource::class,
        MarketResearchReport::class,
        Order::class,
        B2bOrder::class,
        Page::class,
        Product::class,
        ProductAccessory::class,
        PublicAiSelectionRun::class,
        Redirect::class,
        Review::class,
        Supplier::class,
        SupplierApplication::class,
        SupplierSync::class,
        SupplierSyncRun::class,
        TelephonyCall::class,
        TelephonyConnection::class,
        TelephonyEmployee::class,
        User::class,
    ];

    /**
     * Return null when this access layer is not responsible for the decision.
     */
    public static function authorize(User $user, string $ability, array $arguments): ?bool
    {
        $subject = $arguments[0] ?? null;
        if ($subject instanceof Order && $ability === 'update' && $user->isManager()) {
            $current = $subject->exists ? $subject->fresh() : $subject;

            return $current && app(OrderManagerAccess::class)->allows($user, $current);
        }
        if (! $user->isOperationalManager()) {
            return null;
        }

        $modelClass = $subject instanceof Model ? $subject::class : $subject;

        if (! is_string($modelClass) || ! in_array($modelClass, self::ADMIN_PANEL_MODELS, true)) {
            return null;
        }

        if ($modelClass === B2bOrder::class) {
            return $user->canManageB2bOrders()
                && in_array($ability, self::MANAGER_ABILITIES[B2bOrder::class], true);
        }

        return in_array($ability, self::MANAGER_ABILITIES[$modelClass] ?? [], true);
    }
}
