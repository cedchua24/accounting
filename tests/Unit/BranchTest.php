<?php

namespace Tests\Unit;

use App\Models\Branch;
use PHPUnit\Framework\TestCase;

class BranchTest extends TestCase
{
    public function test_branch_code_and_name_are_normalized_to_uppercase(): void
    {
        $branch = new Branch([
            'code' => ' mdr-commonwealth ',
            'name' => ' Mdr Commonwealth ',
        ]);

        $this->assertSame('MDR-COMMONWEALTH', $branch->code);
        $this->assertSame('MDR COMMONWEALTH', $branch->name);
    }
}
