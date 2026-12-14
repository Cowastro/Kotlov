<?php

namespace App\Services\InstallerLeads;

use App\Mail\InstallerLeadMail;
use App\Models\InstallRequest;
use App\Models\InstallRequestLead;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/** Offers new requests for installation to the matching installers by e-mail, once per request. */
class InstallerLeadDispatcher
{
    public function __construct(private readonly InstallerLeadMatcher $matcher) {}

    /** Requests waiting to be offered. */
    public function pending(): Collection
    {
        return InstallRequest::query()
            ->whereNull('leads_sent_at')
            ->whereNull('installer_profile_id')
            ->where('status', 'new')
            ->whereIn('source', (array) config('installer_leads.sources', []))
            ->where('created_at', '>=', now()->subHours((int) config('installer_leads.fresh_hours', 72)))
            ->orderBy('id')
            ->get();
    }

    /**
     * $again offers a request by hand: one already marked as sent (e.g. made before the mailing) or of another source.
     *
     * @return array{matched:int, sent:int, failed:int}
     */
    public function dispatch(InstallRequest $request, bool $again = false): array
    {
        // MySQL counts only changed rows: a second press within the same second «changes» nothing, so a
        // send by hand does not depend on the count.
        $claimed = InstallRequest::query()->whereKey($request->id)
            ->when(! $again, fn ($query) => $query->whereNull('leads_sent_at'))
            ->update(['leads_sent_at' => now()]);
        if ($claimed === 0 && ! $again) {
            return ['matched' => 0, 'sent' => 0, 'failed' => 0];
        }

        $profiles = $this->matcher->candidates($request);
        $sent = 0;
        $failed = 0;

        foreach ($profiles as $profile) {
            $lead = InstallRequestLead::query()->firstOrCreate([
                'install_request_id' => $request->id,
                'installer_profile_id' => $profile->id,
            ]);
            if ($lead->notified_at) {
                continue;
            }

            try {
                Mail::mailer('transactional')->to($this->matcher->email($profile))
                    ->send(new InstallerLeadMail($lead->setRelations(['installRequest' => $request, 'installerProfile' => $profile]), $this->url($lead)));
                $lead->forceFill(['notified_at' => now()])->save();
                $sent++;
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('Installer lead e-mail failed.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
            }
        }

        return ['matched' => $profiles->count(), 'sent' => $sent, 'failed' => $failed];
    }

    /**
     * A request where the client chose the installer (product card): offered to that installer alone, never to
     * the general queue. Respects the mailing switch and the installer's own consent to get requests.
     *
     * @return array{matched:int, sent:int, failed:int}
     */
    public function dispatchToChosen(InstallRequest $request): array
    {
        $profile = $request->installerProfile()->with('user:id,email')->first();
        if (! $profile || ! config('installer_leads.enabled') || ! $profile->lead_notifications || $this->matcher->email($profile) === null) {
            return ['matched' => $profile ? 1 : 0, 'sent' => 0, 'failed' => 0];
        }

        $claimed = InstallRequest::query()->whereKey($request->id)->whereNull('leads_sent_at')->update(['leads_sent_at' => now()]);
        if ($claimed === 0) {
            return ['matched' => 1, 'sent' => 0, 'failed' => 0];
        }

        $lead = InstallRequestLead::query()->firstOrCreate([
            'install_request_id' => $request->id,
            'installer_profile_id' => $profile->id,
        ]);
        try {
            Mail::mailer('transactional')->to($this->matcher->email($profile))
                ->send(new InstallerLeadMail($lead->setRelations(['installRequest' => $request, 'installerProfile' => $profile]), $this->url($lead)));
            $lead->forceFill(['notified_at' => now()])->save();

            return ['matched' => 1, 'sent' => 1, 'failed' => 0];
        } catch (\Throwable $e) {
            Log::warning('Installer lead e-mail failed.', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);

            return ['matched' => 1, 'sent' => 0, 'failed' => 1];
        }
    }

    public function url(InstallRequestLead $lead): string
    {
        return url(URL::temporarySignedRoute('install-leads.show', now()->addDays((int) config('installer_leads.link_days', 7)),
            ['lead' => $lead->id], absolute: false));
    }
}
