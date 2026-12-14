<?php

class pb2bFrontendApiSupplierTenderCriterionFileController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        (new pb2bTenderApplicationService())->downloadCriterionFileForSupplier(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            waRequest::param('application_id', 0, waRequest::TYPE_INT),
            waRequest::param('criterion_id', 0, waRequest::TYPE_INT),
            (int) $this->context->company()->id
        );
    }
}
