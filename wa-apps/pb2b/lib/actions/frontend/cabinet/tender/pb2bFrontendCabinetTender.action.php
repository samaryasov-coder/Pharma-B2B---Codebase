<?php

class pb2bFrontendCabinetTenderAction extends pb2bFrontendCabinetAction
{
    public function executeBuyer()
    {
        $company = $this->context->company();
        $tender_id = waRequest::param('id', 0, waRequest::TYPE_INT);
        $overview = (new pb2bTenderService())->getBuyerOverview($tender_id, $company);
        $application_id = waRequest::get('application', 0, waRequest::TYPE_INT);
        $application_items = array();
        $application_documents = array();
        $items = array();
        $documents = array();
        $prices_visible = false;
        if ($application_id > 0) {
            $tender = $overview['tender'];
            $application = (new pb2bTenderApplicationService())->getApplicationForTender($application_id, $tender);
            $application_items = array_column($application->getItems(), null, 'tender_item_id');
            $application_documents = array_column($application->getDocuments(), null, 'tender_document_id');
            $items = $tender->getItems();
            $documents = $tender->getDocuments(pb2bTenderDocument::KIND_REQUIREMENT);
            $status = pb2bTenderStatus::tryFromId((int) $tender->data['status']);
            $prices_visible = pb2bTenderStatus::isBuyerPriceVisible($status?->value ?? '')
                && $application->getStatusCode() === pb2bTenderApplication::STATUS_SUBMITTED;
        }
        $this->view->assign($overview);
        $this->view->assign(array(
            'tabs' => pb2bTenderPageTab::buyerTender(
                $overview['counts']['participants'],
                $overview['review_started'] || !empty($overview['tender']->data['winner_selection_completed'])
            ),
            'application_id' => $application_id,
            'application_items' => $application_items,
            'application_documents' => $application_documents,
            'items' => $items,
            'documents' => $documents,
            'prices_visible' => $prices_visible,
            'application_tabs' => pb2bTenderPageTab::buyerApplication(),
        ));
        
        $this->setCabinetThemeTemplate('tender/tender.html');
    }

    public function executeSupplier()
    {
        $company = $this->context->company();
        $tender_id = waRequest::param('id', 0, waRequest::TYPE_INT);
        $overview = (new pb2bTenderService())->getSupplierOverview($tender_id, $company);
        $this->view->assign($overview);
        $this->view->assign(array(
            'tabs' => pb2bTenderPageTab::supplierTender($overview['counts']['items'], $overview['counts']['documents']),
        ));
        $this->setCabinetThemeTemplate('tender/tender.html');
    }
}
