<?php

class pb2bSupplierTenderListResource extends pb2bBaseJsonResource
{
    protected array $casts = array(
        'int' => array('id'),
        'string' => array('title', 'number', 'organizer'),
    );

    public function toArray(): array
    {
        $row = $this->resource;
        $types = pb2bWaproHelper::getConfigOption('tender_types', 'id');
        $type = $types[$row['type']] ?? array();
        $is_prequal = ($type['code'] ?? '') === pb2bTenderType::PREQUALIFICATION->value;
        $statuses = pb2bWaproHelper::getConfigOption(
            $is_prequal ? 'prequal_statuses' : 'tender_statuses',
            'id'
        );
        $status = $statuses[$row['status']] ?? array();
        $hide_price = !empty($row['hide_initial_price']);
        $has_application = !empty($row['application_id']);
        $company_type = pb2bCompanyType::tryFrom((string) ($row['organizer_company_type'] ?? ''));
        $organization_type = pb2bOrganizationType::tryFrom((string) ($row['organizer_organization_type'] ?? ''));

        $id = (int) $row['id'];
        if ($is_prequal) {
            $url = wa()->getRouteUrl('pb2b/frontend/cabinetPrequal', array('role' => 'supplier', 'id' => $id));
        } elseif ($has_application && in_array($row['application_status'], pb2bTenderApplicationStatus::submittedStatuses(), true)) {
            $url = pb2bHelper::supplierTenderApplicationUrl($id);
        } else {
            $url = pb2bHelper::supplierTenderUrl($id);
        }

        return array(
            'id' => $row['id'],
            'url' => $url,
            'title' => $row['title'],
            'number' => $row['number'],
            'type' => array(
                'id' => (int) $row['type'],
                'code' => $type['code'] ?? '',
                'name' => $type['name'] ?? '',
            ),
            'status' => array(
                'id' => (int) $row['status'],
                'code' => $status['code'] ?? '',
                'name' => $status['name'] ?? '',
                'tone' => $status['tone'] ?? 'info',
            ),
            'published_at' => $row['published_at'],
            'end_at' => $row['end_at'],
            'organizer' => $row['organizer_name'] ?? '',
            'organizer_type' => $company_type === pb2bCompanyType::ORGANIZATION
                ? ($organization_type?->name() ?? $company_type->shortName())
                : $company_type?->shortName(),
            'categories' => $row['categories'] ?? array(),
            'city' => $row['city'] ?? null,
            'total_price_with_vat' => $hide_price || ($row['total_price_with_vat'] ?? '') === '' ? null : $row['total_price_with_vat'],
            'hide_initial_price' => $hide_price,
            'approval_required' => !empty($row['approval_required']),
            'requires_prequalification' => !empty($row['past_prequal_tender_id']),
            'has_application' => $has_application,
            'application_status' => $has_application ? $row['application_status'] : null,
        );
    }
}
