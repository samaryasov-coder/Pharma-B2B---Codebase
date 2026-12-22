<?php

class pb2bFrontendCabinetTenderParticipationAction extends pb2bFrontendCabinetAction
{
    public function executeBuyer()
    {
        throw new waException('Страница только для поставщика', pb2bHttpStatus::FORBIDDEN);
    }

    public function executeSupplier()
    {
        $this->view->assign((new pb2bTenderApplicationService())->getParticipation(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            $this->context->company()
        ));

        $this->setCabinetThemeTemplate('tender/tender-participation.html');
    }
}
