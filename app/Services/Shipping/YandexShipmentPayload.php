<?php

namespace App\Services\Shipping;

use App\Models\Order;
use App\Models\YandexShipment;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class YandexShipmentPayload
{
    public const COORDINATES = ['warehouse' => [27.694916, 53.822086], 'office' => [27.694377, 53.831659]];

    public function defaults(Order $order): array
    {
        return ['order_id' => $order->id, 'pickup_point' => 'warehouse', 'sender_name' => 'Склад KOTLOV', 'sender_email' => 'info@kotlov.by',
            'recipient_name' => $order->customer_name, 'recipient_phone' => '+'.PhoneNumber::normalize(PhoneNumber::format($order->customer_phone)),
            'destination' => collect([$order->delivery_city, $order->delivery_address])->filter()->implode(', '),
            'tariff' => 'express', 'cargo_type' => 'van', 'cargo_loaders' => 0,
            'packages' => [['title' => 'Заказ '.$order->number, 'cost_value' => max(0, (float) $order->subtotal - (float) $order->discount), 'quantity' => 1]],
            'notify_client' => true];
    }

    public function build(Order $order, array $input): array
    {
        $input['recipient_phone'] = '+'.PhoneNumber::normalize(PhoneNumber::format($input['recipient_phone'] ?? null));
        $d = Validator::make($input, [
            'pickup_point' => ['required', Rule::in(['warehouse', 'office'])], 'sender_name' => ['required', 'string', 'max:100'], 'sender_email' => ['required', 'email', 'max:150'],
            'recipient_name' => ['required', 'string', 'max:150'], 'recipient_phone' => ['required', 'string', 'regex:/^\+375[0-9]{9}$/D'],
            'destination' => ['required', 'string', 'min:8', 'max:500'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:23,33'], 'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:51,57'],
            'porch' => ['nullable', 'string', 'max:30'], 'floor' => ['nullable', 'string', 'max:30'], 'flat' => ['nullable', 'string', 'max:30'], 'door_code' => ['nullable', 'string', 'max:100'],
            'comment' => ['nullable', 'string', 'max:1500'], 'tariff' => ['required', Rule::in(['courier', 'express', 'cargo'])],
            'cargo_type' => ['required_if:tariff,cargo', Rule::in(['van', 'lcv_m', 'lcv_l'])], 'cargo_loaders' => ['nullable', 'integer', 'between:0,2'],
            'packages' => ['required', 'array', 'min:1', 'max:30'], 'packages.*.title' => ['required', 'string', 'max:200'],
            'packages.*.weight' => ['required', 'numeric', 'min:0.01', 'max:1400'],
            'packages.*.length' => ['required', 'numeric', 'min:1', 'max:380'], 'packages.*.width' => ['required', 'numeric', 'min:1', 'max:180'], 'packages.*.height' => ['required', 'numeric', 'min:1', 'max:180'],
            'packages.*.quantity' => ['required', 'integer', 'between:1,50'], 'packages.*.cost_value' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'notify_client' => ['required', 'boolean'], 'pickup_at' => ['nullable', 'date', 'after:now'],
        ])->validate();
        YandexDeliveryTariffs::validate($d);
        $point = YandexDeliverySettings::PICKUP_POINTS[$d['pickup_point']];
        $destination = ['fullname' => trim($d['destination'])];
        if (filled($d['longitude'] ?? null) && filled($d['latitude'] ?? null)) {
            $destination['coordinates'] = [(float) $d['longitude'], (float) $d['latitude']];
        }
        foreach (['porch' => 'porch', 'floor' => 'sfloor', 'flat' => 'sflat', 'door_code' => 'door_code', 'comment' => 'comment'] as $field => $key) {
            if (filled($d[$field] ?? null)) {
                $destination[$key] = $d[$field];
            }
        }
        $requirements = ['taxi_class' => $d['tariff']];
        if ($d['tariff'] === 'cargo') {
            $requirements += ['cargo_type' => $d['cargo_type'], 'cargo_loaders' => (int) ($d['cargo_loaders'] ?? 0)];
        }
        $items = [];
        foreach ($d['packages'] as $i => $package) {
            $items[] = ['extra_id' => 'parcel-'.($i + 1), 'title' => $package['title'], 'quantity' => (int) $package['quantity'], 'weight' => (float) $package['weight'],
                'size' => ['length' => $package['length'] / 100, 'width' => $package['width'] / 100, 'height' => $package['height'] / 100],
                'cost_value' => number_format((float) $package['cost_value'], 2, '.', ''), 'cost_currency' => 'BYN', 'pickup_point' => 1, 'dropoff_point' => 2];
        }
        $body = ['items' => $items, 'route_points' => [
            ['point_id' => 1, 'visit_order' => 1, 'type' => 'source', 'address' => ['fullname' => $point['address'], 'coordinates' => self::COORDINATES[$d['pickup_point']],
                'comment' => 'KOTLOV. Заказ '.$order->number.'. Свяжитесь со складом перед забором. Товар оплачен; деньги с получателя не взимать.'],
                'contact' => ['name' => $d['sender_name'], 'phone' => $point['phone'], 'email' => $d['sender_email']], 'skip_confirmation' => false],
            ['point_id' => 2, 'visit_order' => 2, 'type' => 'destination', 'address' => $destination, 'contact' => ['name' => $d['recipient_name'], 'phone' => $d['recipient_phone']],
                'external_order_id' => $order->number, 'skip_confirmation' => false],
        ], 'client_requirements' => $requirements, 'emergency_contact' => ['name' => $d['sender_name'], 'phone' => $point['phone']],
            'skip_door_to_door' => false, 'skip_client_notify' => ! $d['notify_client'], 'skip_emergency_notify' => false, 'optional_return' => false, 'auto_accept' => false];
        if (filled($d['pickup_at'] ?? null)) {
            $body['due'] = Carbon::parse($d['pickup_at'], 'UTC')->utc()->toIso8601String();
        }

        return $body;
    }

    public function formValues(YandexShipment $shipment): array
    {
        $p = $shipment->pending_payload ?? $shipment->payload;
        $source = $p['route_points'][0];
        $destination = $p['route_points'][1];
        $address = $destination['address'];

        return array_replace($this->defaults($shipment->order), [
            'pickup_point' => ($source['address']['coordinates'] ?? []) === self::COORDINATES['office'] ? 'office' : 'warehouse',
            'sender_name' => $source['contact']['name'], 'sender_email' => $source['contact']['email'],
            'recipient_name' => $destination['contact']['name'], 'recipient_phone' => $destination['contact']['phone'], 'destination' => $address['fullname'],
            'longitude' => $address['coordinates'][0] ?? null, 'latitude' => $address['coordinates'][1] ?? null,
            'porch' => $address['porch'] ?? null, 'floor' => $address['sfloor'] ?? null, 'flat' => $address['sflat'] ?? null, 'door_code' => $address['door_code'] ?? null, 'comment' => $address['comment'] ?? null,
            'tariff' => $p['client_requirements']['taxi_class'], 'cargo_type' => $p['client_requirements']['cargo_type'] ?? 'van', 'cargo_loaders' => $p['client_requirements']['cargo_loaders'] ?? 0,
            'notify_client' => ! $p['skip_client_notify'], 'pickup_at' => isset($p['due']) ? Carbon::parse($p['due'])->utc()->format('Y-m-d H:i:s') : null,
            'packages' => array_map(fn ($i) => ['title' => $i['title'], 'quantity' => $i['quantity'], 'weight' => $i['weight'], 'cost_value' => $i['cost_value'],
                'length' => $i['size']['length'] * 100, 'width' => $i['size']['width'] * 100, 'height' => $i['size']['height'] * 100], $p['items']),
        ]);
    }

    /** Pricing request deliberately excludes contacts, goods value and all claim controls. */
    public function calculatorRequest(array $input): array
    {
        $data = Validator::make($input, [
            'pickup_point' => ['required', Rule::in(['warehouse', 'office'])],
            'destination' => ['required', 'string', 'min:8', 'max:500'],
            'tariff' => ['required', Rule::in(['courier', 'express', 'cargo'])],
            'cargo_type' => ['required_if:tariff,cargo', Rule::in(['van', 'lcv_m', 'lcv_l'])],
            'cargo_loaders' => ['nullable', 'integer', 'between:0,2'],
            'packages' => ['required', 'array', 'min:1', 'max:30'],
            'packages.*.weight' => ['required', 'numeric', 'min:0.01', 'max:1400'],
            'packages.*.length' => ['required', 'numeric', 'min:1', 'max:380'],
            'packages.*.width' => ['required', 'numeric', 'min:1', 'max:180'],
            'packages.*.height' => ['required', 'numeric', 'min:1', 'max:180'],
            'packages.*.quantity' => ['required', 'integer', 'between:1,50'],
        ])->validate();
        YandexDeliveryTariffs::validate($data);
        $point = YandexDeliverySettings::PICKUP_POINTS[$data['pickup_point']];
        $requirements = ['taxi_class' => $data['tariff']];
        if ($data['tariff'] === 'cargo') {
            $requirements += ['cargo_type' => $data['cargo_type'], 'cargo_loaders' => (int) ($data['cargo_loaders'] ?? 0)];
        }
        $body = [
            'items' => array_map(fn ($p) => ['quantity' => (int) $p['quantity'], 'weight' => (float) $p['weight'],
                'size' => ['length' => $p['length'] / 100, 'width' => $p['width'] / 100, 'height' => $p['height'] / 100],
                'pickup_point' => 1, 'dropoff_point' => 2], $data['packages']),
            'route_points' => [
                ['id' => 1, 'fullname' => $point['address'], 'coordinates' => self::COORDINATES[$data['pickup_point']]],
                ['id' => 2, 'fullname' => trim($data['destination'])],
            ],
            'requirements' => $requirements, 'skip_door_to_door' => false,
        ];

        return ['input' => $data, 'body' => $body];
    }

    public function quoteBody(array $body): array
    {
        return ['items' => array_map(fn ($item) => array_intersect_key($item, array_flip(['size', 'weight', 'quantity', 'pickup_point', 'dropoff_point'])), $body['items']),
            'route_points' => array_map(fn ($point) => ['id' => $point['point_id']] + $point['address'], $body['route_points']),
            'requirements' => $body['client_requirements'], 'skip_door_to_door' => $body['skip_door_to_door']];
    }

    public function fingerprint(Order $order): string
    {
        return hash('sha256', json_encode([$order->customer_name, $order->customer_phone, $order->total, $order->subtotal, $order->discount, $order->delivery_city, $order->delivery_address,
            $order->items()->orderBy('id')->get(['id', 'product_name', 'quantity', 'price', 'total'])->toArray()], JSON_UNESCAPED_UNICODE));
    }
}
