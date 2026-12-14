<?php
class pb2bFrontendCabinetTendersAction extends pb2bFrontendCabinetAction
{
    public function executeBuyer()
    {
        $this->assignTypeFilters();
        $this->setCabinetThemeTemplate('tender/tenders.html');
    }

    private function assignTypeFilters(bool $include_auction = false): void
    {
        $type_filters = array();
        foreach ((array) pb2bWaproHelper::getConfigOption('tender_types') as $type) {
            if (empty($type['code']) || (!$include_auction && (string) ($type['code'] ?? '') === pb2bTenderType::AUCTION->value)) {
                continue;
            }
            $type_filters[] = array(
                'code' => (string) $type['code'],
                'label' => (string) ($type['modal_name'] ?? $type['name'] ?? $type['code']),
            );
        }
        $this->view->assign('tender_type_filters', $type_filters);
    }

    public function executeSupplier()
    {
        $this->assignTypeFilters(true);
        $this->setCabinetThemeTemplate('tender/tenders.html');
    }
}
