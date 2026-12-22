<?php
class pb2bDocflowRequestModel extends pb2bWaproModel
{
    protected $table = 'pb2b_docflow_request';
    public function lockById(int $id): void
    {
        $this->query('SELECT id FROM ' . $this->table . ' WHERE id = i:id FOR UPDATE', array('id' => $id));
    }

}