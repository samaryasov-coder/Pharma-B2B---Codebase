<?php
class pb2bFrontendCabinetTendersAction extends pb2bFrontendCabinetAction
{
    public function executeBuyer()
    {
        $type_filters = array();
        foreach ((array) pb2bWaproHelper::getConfigOption('tender_types') as $type) {
            if (empty($type['code']) || (string) ($type['code'] ?? '') === pb2bTenderType::AUCTION->value) {
                continue;
            }
            $type_filters[] = array(
                'code' => (string) $type['code'],
                'label' => (string) ($type['modal_name'] ?? $type['name'] ?? $type['code']),
            );
        }
        $this->view->assign('tender_type_filters', $type_filters);
        $this->setCabinetThemeTemplate('tender/tenders.html');
    }

    public function executeSupplier()
    {
        //TODO переделать в получение объектов из коллекции  
        $company = $this->context->company();
        $items = array_merge(
            (new pb2bTenderApplicationService())->listForSupplier((int) $company->id),
            (new pb2bPrequalService())->listFromSupplier($company)
        );
        // вапще ужас
        foreach ($items as &$item) {
            $item['deadline'] = pb2bHelper::resolveTenderDeadline((string) ($item['tender']['end_at'] ?? ''), false);
            $item['requirements'] = array();
            if (($item['tender']['type']['code'] ?? '') !== pb2bTenderType::PREQUALIFICATION->value) {
                if (!empty($item['card']['requires_prequalification'])) {
                    $item['requirements'][] = 'Требуется предварительная квалификация';
                }
                if (!empty($item['tender']['approval_required'])) {
                    $item['requirements'][] = 'Требуется одобрение поставщика';
                }
            }
        }
        unset($item);
        $this->view->assign('items', $items);
        $this->setCabinetThemeTemplate('tender/tenders.html');
    }
}
