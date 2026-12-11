<?php

/**
 * Wizard участия поставщика: cabinet/supplier/tender/<id>/participation/
 */
class pb2bFrontendCabinetTenderParticipationAction extends pb2bFrontendCabinetAction
{
    public function executeBuyer()
    {
        throw new waException('Страница только для поставщика', pb2bHttpStatus::FORBIDDEN);
    }

    public function executeSupplier()
    {
        $company = $this->context->company();
        $tender = (new pb2bTenderService())->getFromSupplier(waRequest::param('id', 0, waRequest::TYPE_INT), $company);
        if ($tender->isReceptionDeadlinePassed()) throw new waException('Срок подачи заявок истёк', pb2bHttpStatus::CONFLICT);

        $application = $tender->getApplicationBySupplier((int) $company->id);

        $service = new pb2bTenderApplicationService();
        $steps = $service->getParticipationSteps($tender);
        $step = $service->getCurrentParticipationStep($steps, $application, $tender, waRequest::get('step', '', waRequest::TYPE_STRING_TRIM));
        $tender_url = '/cabinet/supplier/tender/' . (int) $tender->id . '/';
        $this->view->assign(array(
            'steps' => $steps,
            'step' => $step->value,
            'nonprice_done' => $service->canAccessProposal($application, $tender),
            'tender' => $tender,
            'application' => $application,
            'back_url' => $tender_url,
            'participation_url' => $tender_url . 'participation/',
            'can_edit' => !$application || $application->canEdit($tender),
        ));
        if ($step === pb2bTenderParticipationStep::NON_PRICE) {
            $this->view->assign(array(
                'criteria' => $tender->getCriteria(),
                'app_criteria' => $application ? array_column($application->getCriteria(), null, 'criterion_id') : array(),
            ));
        } elseif ($step === pb2bTenderParticipationStep::PROPOSAL) {
            $this->view->assign(array(
                'items' => $tender->getItems(!empty($tender->data['hide_initial_price'])),
                'documents' => $tender->getDocuments(pb2bTenderDocument::KIND_REQUIREMENT),
                'app_items' => $application ? array_column($application->getItems(), null, 'tender_item_id') : array(),
                'app_documents' => $application ? array_column($application->getDocuments(), null, 'tender_document_id') : array(),
            ));
        }

        $this->setThemeTemplate('html/cabinet/supplier/tender/tender-participation.html');
    }
}
