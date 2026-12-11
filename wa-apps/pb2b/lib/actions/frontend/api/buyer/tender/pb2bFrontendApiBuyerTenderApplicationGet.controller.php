<?php

/**
 * GET api/buyer/tender/<id>/applications/<application_id>/ — карточка заявки.
 * items/documents/criteria; price_per_unit только после вскрытия.
 */
class pb2bFrontendApiBuyerTenderApplicationGetController extends pb2bFrontendCabinetController
{
    use pb2bFrontendApiBuyerTenderTrait;

    public function executeBuyer(): void
    {
        $company = $this->context->company();
        $tender_id = waRequest::param('id', 0, waRequest::TYPE_INT);
        $application_id = waRequest::param('application_id', 0, waRequest::TYPE_INT);

        $tender = $this->tenderService()->getTenderFromBuyer($tender_id, $company);
        $application = $this->applicationService()->getApplicationForTender($application_id, $tender);

        $offer = pb2bTenderApplicationResource::make($application)
            ->withItems($application->getItems())
            ->withDocuments($application->getDocuments())
            ->withCriteria($application->getCriteria());

        $this->response = $this->ok($offer->buyerOffer(
            $tender,
            new pb2bCompany((int) $application->data['supplier_company_id']),
            $tender->getItems(),
            $tender->getCriteria(),
            $tender->getDocuments(pb2bTenderDocument::KIND_REQUIREMENT)
        ));
    }
}
