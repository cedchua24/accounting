<?php

namespace Tests\Unit;

use App\Models\Payment;
use PHPUnit\Framework\TestCase;

class PaymentRecordCodeTest extends TestCase
{
    public function test_purchase_order_payment_uses_source_po_and_internal_branch_ids(): void
    {
        $this->assertSame(
            'PAY-15-PO3119-20261207-B1',
            Payment::formatRecordCode(15, '20261207', 3119, 1),
        );
    }

    public function test_company_wide_payment_omits_po_and_branch_segments(): void
    {
        $this->assertSame(
            'PAY-16-20261207',
            Payment::formatRecordCode(16, '20261207'),
        );
    }

    public function test_customer_collection_uses_collection_prefix_and_shop_order_id(): void
    {
        $this->assertSame(
            'CO-17-83415-20261207-B1',
            Payment::formatRecordCode(17, '20261207', 83415, 1, 'CO', ''),
        );
    }
}
