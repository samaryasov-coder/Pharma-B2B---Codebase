<?php
class pb2bFrontendCabinetTendersBuyerFormAction extends pb2bFrontendCabinetBuyerFormAction
{
    protected string $module = 'tender';

    public function methodAction()
    {
        $this->view->assign('methods', pb2bTenderService::getCreateModalMethods());
    }
}
