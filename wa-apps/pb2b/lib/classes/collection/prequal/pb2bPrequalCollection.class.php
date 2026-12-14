<?php

class pb2bPrequalCollection extends pb2bWaproCollection
{
    public function getBuyerList(int $company_id): array
    {
        $this->model->setWhere(array('reviewer_id' => array('value' => $company_id)));
        return $this->getCollection(array(
            'key' => false,
            'select' => array('id' => null, 'procedure_code' => null, 'title' => null, 'status' => null, 'is_private' => null, 'accept_start_datetime' => null, 'accept_end_datetime' => null, 'create_datetime' => null, 'update_datetime' => null),
            'order' => array('update_datetime' => 'DESC', 'id' => 'DESC'),
        ));
    }
    protected function addWhereSupplierList(array $filters): void
    {
        $invitations = new pb2bPrequalInvitationModel();
        $invitations->setWhere(array(
            'supplier_company_id' => array('value' => $filters['company_id']),
        ));
        $invitations->setSelect(array('prequal_id' => null));

        $unavailable_prequals = new pb2bPrequalModel();
        $unavailable_prequals->setSelect(array('id' => null));
        $unavailable_prequals->setWhere(array(
            'is_private' => array('simile' => 'NOT IN', 'value' => array(0)),
            'id' => array('simile' => 'NOT IN', 'value' => array('sub' => $invitations)),
        ));

        $this->model->setJoin(array(array(
            'right' => new pb2bCompanyModel(),
            'on' => array('reviewer_id' => 'id'),
            'type' => 'LEFT',
            'as' => 'C',
        )));

        $visible_status_ids = pb2bPrequalStatus::supplierVisibleIds();
        $where = array(
            'reviewer_id' => array('simile' => '!=', 'value' => $filters['company_id']),
            'id' => array('simile' => 'NOT IN', 'value' => array('sub' => $unavailable_prequals)),
            'status' => array('simile' => 'IN', 'value' => $visible_status_ids ?: array(-1)),
        );
        $logic = array('reviewer_id' => 1, 'id' => 1, 'status' => 1);

        if ($filters['search'] !== '') {
            $search = '%' . strtr($filters['search'], array('\\' => '\\\\', '%' => '\\%', '_' => '\\_')) . '%';
            $where['title'] = array('simile' => 'LIKE', 'value' => $search);
            $where['procedure_code'] = array('simile' => 'LIKE', 'value' => $search);
            $logic[] = array('logic' => 'OR', 'fields' => array('title' => 1, 'procedure_code' => 1));
        }

        $this->model->addWhere($where, $logic);
    }
}
