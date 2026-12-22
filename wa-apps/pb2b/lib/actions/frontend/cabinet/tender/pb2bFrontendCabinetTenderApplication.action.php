<?php

class pb2bFrontendCabinetTenderApplicationAction extends pb2bFrontendCabinetAction
{
    public function executeBuyer()
    {
        throw new waException('Страница только для поставщика', pb2bHttpStatus::FORBIDDEN);
    }

    public function executeSupplier()
    {
        $company = $this->context->company();
        $tender_id = waRequest::param('id', 0, waRequest::TYPE_INT);
        $tender = (new pb2bTenderService())->getTenderFromSupplier($tender_id, $company);

        $application = $tender->getApplicationBySupplier((int) $company->id);
        if (!$application) throw new waException('Заявка не найдена', pb2bHttpStatus::NOT_FOUND);
        
        if (!pb2bTenderApplicationPolicy::view($application, $company)) 
            throw new waException('Заявка не доступна', pb2bHttpStatus::FORBIDDEN);
        

        $this->view->assign(array(
            'tender' => $tender,
            'organizer' => $tender->getOrganizer(),
            'application' => $application,

            'positions' => $application->getItems(),
            
            'requested_documents' => $tender->getDocuments(pb2bTenderDocument::KIND_REQUIREMENT),
            'application_documents' => $application->getDocuments(),
            
            'criteria' => $tender->getCriteria(),
            'application_criteria' => $application->getCriteria(),
            
            'tender_url' => pb2bHelper::supplierTenderUrl($tender_id),
            'edit_url' => pb2bHelper::supplierTenderParticipationUrl($tender_id),
            'tabs' => pb2bTenderPageTab::supplierApplication(),
        ));
        $this->setCabinetThemeTemplate('tender/tender-application.html');
    }
}
