<?php

namespace App\Models\Concerns;

use App\Http\Middleware\CaptureLeadSource;

/** Copies the visitor's first-touch source (see CaptureLeadSource) onto a lead created during a site request. */
trait RecordsLeadSource
{
    public static function bootRecordsLeadSource(): void
    {
        static::creating(function (self $model): void {
            // Staff create leads in the admin on a customer's behalf; their own visits are not a marketing channel.
            if (! app()->bound('request') || auth()->user()?->isManager() === true) {
                return;
            }

            $source = request()->attributes->get(CaptureLeadSource::ATTRIBUTE);
            if (! is_array($source)) {
                return;
            }

            foreach (CaptureLeadSource::FIELDS as $field) {
                if (filled($source[$field] ?? null) && blank($model->getAttribute($field))) {
                    $model->setAttribute($field, $source[$field]);
                }
            }
        });
    }
}
