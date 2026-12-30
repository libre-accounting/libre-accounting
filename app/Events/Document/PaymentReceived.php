<?php

namespace App\Events\Document;

use App\Abstracts\Event;
use App\Traits\Transactions;
use Illuminate\Http\Request;

class PaymentReceived extends Event
{
    use Transactions;

    public $document;

    public $request;

    /**
     * Create a new event instance.
     *
     * @param $document
     */
    public function __construct($document, $request = [])
    {
        $this->document = $document;

        // A customer who sends this chooses only the method, the rest comes from the invoice
        if ($request instanceof Request && ($request->isPortal($document->company_id) || $request->isSigned($document->company_id))) {
            $request = ['type' => 'income', 'payment_method' => $request['payment_method']];
        }

        if (empty($request['number'])) {
            $request['number'] = $this->getNextTransactionNumber();
        }

        $this->request  = $request;
    }
}
