<?php

namespace DetekPay;

class DetekPayException extends \RuntimeException
{
    public int $status;
    public mixed $data;

    public function __construct(string $message, int $status = 0, mixed $data = null)
    {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->data = $data;
    }
}
