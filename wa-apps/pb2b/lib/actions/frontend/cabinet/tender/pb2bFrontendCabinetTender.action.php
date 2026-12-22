<?php

class pb2bFrontendCabinetTenderAction extends pb2bFrontendCabinetAction
{
    public function executeBuyer()
    {
        $company = $this->context->company();
        $tender = (new pb2bTenderService())->getTenderFromBuyer(waRequest::param('id', 0, waRequest::TYPE_INT), $company);

        $this->view->assign(array(
            'tender' => $tender,
            'status' => $tender->getStatus(),
            'type' => $tender->getType(),
            'invitations' => $tender->getInvitations(),
            'applications' => $tender->getApplications(),
            'organizer' => $company,
            'can_edit' => $tender->canEdit(),
            'can_start_review' => $tender->canStartReview(),
            'can_select_winner' => $tender->canSelectWinner(),
            'tabs' => pb2bTenderPageTab::buyerTender(),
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
