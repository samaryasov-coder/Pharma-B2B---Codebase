<?php

class pb2bFrontendApiBuyerPrequalApplicationDocumentsDownloadController extends pb2bFrontendCabinetController
{
    protected function executeBuyer(): void
    {
        (new pb2bPrequalApplicationService())->downloadDocumentsFromBuyer(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            waRequest::param('application_id', 0, waRequest::TYPE_INT),
            $this->context->company()
        );
        exit;
    }
}
