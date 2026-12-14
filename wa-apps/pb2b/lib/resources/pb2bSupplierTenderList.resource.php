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
        $statuses = pb2bWaproHelper::getConfigOption(
            ($type['code'] ?? '') === pb2bTenderType::PREQUALIFICATION->value ? 'prequal_statuses' : 'tender_statuses',
            'id'
        );
        $status = $statuses[$row['status']] ?? array();
        $hide_price = !empty($row['hide_initial_price']);
        $has_application = !empty($row['application_id']);
        $company_type = pb2bCompanyType::tryFrom((string) ($row['organizer_company_type'] ?? ''));
        $organization_type = pb2bOrganizationType::tryFrom((string) ($row['organizer_organization_type'] ?? ''));

        return array(
            'id' => $row['id'],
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
            'budget' => $hide_price || ($row['budget'] ?? '') === '' ? null : $row['budget'],
            'hide_initial_price' => $hide_price,
            'approval_required' => !empty($row['approval_required']),
            'requires_prequalification' => !empty($row['past_prequal_tender_id']),
            'has_application' => $has_application,
            'application_status' => $has_application ? $row['application_status'] : null,
        );
    }
}
