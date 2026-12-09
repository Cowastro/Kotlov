<?php

namespace App\Services\Crm;

use App\Filament\Resources\ContactRequests\ContactRequestResource;
use App\Models\ContactCheckoutLink;
use App\Models\ContactRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\SmsByClient;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ContactCheckoutOffers
{
    public const ATTRIBUTE = 'contact_checkout_offer';

    public function canManage(ContactRequest $lead, ?User $actor): bool
    {
        return $actor?->is_active && $actor->isManager() && (int) auth()->id() === (int) $actor->id
            && ContactRequestResource::canEdit($lead)
            && ($actor->isAdmin() || ! $lead->responsible_user_id || (int) $lead->responsible_user_id === (int) $actor->id)
            && ! $lead->archived_at && in_array($lead->status, ContactRequest::OPEN_STATUSES, true) && ! $lead->order_id;
    }

    public function create(ContactRequest $lead, User $actor, array $data): ContactCheckoutLink
    {
        Validator::make($data, ['product_id' => ['required', 'integer', 'exists:products,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'retail_price' => ['required', 'numeric', 'min:0.01', 'max:9999999.99', 'decimal:0,2'],
            'approved' => ['required', 'accepted']])->validate();

        return DB::transaction(function () use ($lead, $actor, $data) {
            $lead = ContactRequest::query()->lockForUpdate()->findOrFail($lead->id);
            abort_unless($this->canManage($lead, $actor), 403);
            $phone = PhoneNumber::normalize($lead->phone);
            if (! $phone || ! preg_match('/^\d{10,15}$/D', $phone)) {
                throw ValidationException::withMessages(['phone' => 'Сначала сохраните корректный телефон обращения.']);
            }
            $product = Product::query()->withSupplierChannels()->findOrFail($data['product_id']);
            if (! $product->canBeAddedToCart()) {
                throw ValidationException::withMessages(['product_id' => 'Товар сейчас недоступен для оформления.']);
            }
            ContactCheckoutLink::where('contact_request_id', $lead->id)->whereNull('order_id')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');

            return ContactCheckoutLink::create([
                'contact_request_id' => $lead->id, 'product_id' => $product->id, 'approved_by' => $actor->id,
                'quantity' => $data['quantity'], 'retail_price' => $data['retail_price'],
                'token_hash' => hash('sha256', $token), 'token_encrypted' => $token, 'expires_at' => now()->addDay(),
            ]);
        });
    }

    public function url(ContactCheckoutLink $link): string
    {
        return rtrim(config('app.url'), '/').'/o/'.$link->token_encrypted;
    }

    public function smsText(ContactCheckoutLink $link): string
    {
        return 'KOTLOV.BY: оформить заказ '.number_format($link->retail_price * $link->quantity, 2, '.', '').' BYN: '.$this->url($link);
    }

    public function resolve(string $token): ContactCheckoutLink
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{22}$/D', $token), 404);

        return ContactCheckoutLink::where('token_hash', hash('sha256', $token))->firstOrFail();
    }

    public function assertUsable(ContactCheckoutLink $link): void
    {
        abort_if($link->revoked_at || $link->expires_at->lte(now()), 410, 'Срок ссылки истёк. Попросите менеджера подготовить новую.');
        abort_if($link->order_id || $link->lead?->order_id, 409, 'Заказ по этому обращению уже принят.');
        abort_if(! $link->lead || $link->lead->archived_at || ! in_array($link->lead->status, ContactRequest::OPEN_STATUSES, true), 410, 'Предложение больше не действует.');
        $product = Product::query()->withSupplierChannels()->find($link->product_id);
        abort_unless($product?->canBeAddedToCart(), 410, 'Товар больше недоступен. Свяжитесь с менеджером.');
    }

    public function cart(ContactCheckoutLink $link): array
    {
        $product = $link->product()->with('category')->firstOrFail();

        return [$product->id => ['id' => $product->id, 'name' => $product->name, 'slug' => $product->slug,
            'sku' => $product->sku, 'image' => $product->image_url, 'category_slug' => $product->category?->slug ?? 'catalog',
            'quantity' => $link->quantity, 'price' => (float) $link->retail_price, 'pricing_type' => 'retail']];
    }

    public function lockForCheckout(Request $request): ?ContactCheckoutLink
    {
        $offer = $request->attributes->get(self::ATTRIBUTE);
        if (! $offer instanceof ContactCheckoutLink) {
            return null;
        }
        ContactRequest::query()->lockForUpdate()->findOrFail($offer->contact_request_id);
        $locked = ContactCheckoutLink::query()->lockForUpdate()->findOrFail($offer->id);
        $this->assertUsable($locked);

        return $locked;
    }

    public function attach(?ContactCheckoutLink $link, Order $order): void
    {
        if (! $link) {
            return;
        }
        $link->update(['order_id' => $order->id, 'confirmed_at' => now()]);
        // Same lead.order_id relationship used by the native quick-order action.
        ContactRequest::whereKey($link->contact_request_id)->update(['order_id' => $order->id]);
        $order->managerComments()->create([
            'user_id' => $link->approved_by, 'author_name' => User::find($link->approved_by)?->name ?? 'Отдел продаж KOTLOV.BY',
            'body' => 'Оформлено клиентом по ссылке из обращения №'.$link->contact_request_id.'. '
                .ContactRequestResource::getUrl('view', ['record' => $link->contact_request_id], panel: 'admin'),
        ]);
    }

    public function sendSms(ContactCheckoutLink $link, User $actor): void
    {
        $phone = DB::transaction(function () use ($link, $actor) {
            $lead = ContactRequest::query()->lockForUpdate()->findOrFail($link->contact_request_id);
            $locked = ContactCheckoutLink::query()->lockForUpdate()->findOrFail($link->id);
            abort_unless($this->canManage($lead, $actor), 403);
            $this->assertUsable($locked);
            abort_unless(app(SmsByClient::class)->configuredForSms(), 409, 'Канал SMS не настроен.');
            // An uncertain send is never retried automatically.
            abort_if($locked->sms_attempted_at, 409, 'Отправка уже запрошена. Проверьте её результат перед повтором.');
            $phone = PhoneNumber::normalize($lead->phone);
            abort_unless($phone && preg_match('/^\d{10,15}$/D', $phone), 409, 'Телефон обращения некорректен.');
            $locked->update(['sms_attempted_at' => now(), 'sms_requested_by' => $actor->id]);

            return '+'.PhoneNumber::normalize($lead->phone);
        });
        $id = app(SmsByClient::class)->sendSms($phone, (string) config('services.sms_by.alphaname_id'), $this->smsText($link));
        $link->update(['sms_id' => $id, 'sms_sent_at' => now()]);
    }
}
