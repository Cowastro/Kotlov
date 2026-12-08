<?php

namespace App\Services\OfficeAudit;

final class OfficeAudit
{
    public function run(OfficeAuditOptions $options): array
    {
        $r = new OfficeAuditReport($options);
        foreach ($options->scopes as $scope) {
            $audit = match ($scope) {
                'mail' => new OfficeMailAudit,
                'orders' => new OfficeOrdersAudit,
                'suppliers' => new OfficeSuppliersAudit,
            };
            $audit->run($r);
        }

        return $r->result();
    }
}
