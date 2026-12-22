<?php
class pb2bDocflowRequestItemHistoryModel extends pb2bWaproModel
{
    public $table = 'pb2b_docflow_request_item_history';
    public function getRejectionReason(int $item_id): ?string
    {
        $reason = $this->query(
            'SELECT comment FROM ' . $this->table . ' WHERE request_item_id = i:item AND status_to = s:status ORDER BY id DESC LIMIT 1',
            array('item' => $item_id, 'status' => pb2bDocflowRequestItemStatus::REJECTED->value)
        )->fetchField();
        return $reason === false ? null : $reason;
    }

}