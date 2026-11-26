<?php

namespace Tests\Unit\Support;

use App\Support\CedexLocation;
use PHPUnit\Framework\TestCase;

/**
 * ISO / CEDEX 9897 four-character locations, as IICL's "Overview of ISO
 * Location Codes" (5 Apr 2026) writes them.
 */
class CedexLocationTest extends TestCase
{
    public function test_the_iicl_examples_are_valid_on_a_40_foot_box(): void
    {
        foreach (['RT2N', 'RB23', 'RX0N', 'RG6N', 'DH2N', 'DB1N', 'FB3N', 'TX9N', 'TL3N', 'BL1N', 'IXXX', 'BR80', 'BL0N', 'UX8N', 'UL9N', 'UR8N', 'EXXX', 'XXXX', 'RBXX'] as $code) {
            $this->assertNull(CedexLocation::error($code, '40'), $code);
        }
    }

    public function test_a_20_foot_box_has_five_sections(): void
    {
        $this->assertNull(CedexLocation::error('RB45', '20'));
        $this->assertNull(CedexLocation::error('LT5N', '20'));
        $this->assertStringContainsString('1 to 5', CedexLocation::error('RB6N', '20'));
        $this->assertNotNull(CedexLocation::error('BR80', '20'), 'Section 10 does not exist on a 20\'.');
        $this->assertNull(CedexLocation::error('RB6N', null), 'Length unknown: up to 10.');
    }

    public function test_ends_count_four_positions_across_the_width(): void
    {
        $this->assertNull(CedexLocation::error('DB14', '40'));
        $this->assertNotNull(CedexLocation::error('DB5N', '40'));
        $this->assertSame('Door end · bottom half · positions 1-4', CedexLocation::describe('DB14'));
    }

    public function test_rows_belong_to_their_faces(): void
    {
        $this->assertNotNull(CedexLocation::error('RR2N', '40'), 'A side has no right half.');
        $this->assertNotNull(CedexLocation::error('TH2N', '40'), 'A roof has no high row.');
        $this->assertNotNull(CedexLocation::error('IB2N', '40'), 'Interior takes no row: IXXX.');
        $this->assertNotNull(CedexLocation::error('QB2N', '40'), 'Q is not a face.');
    }

    public function test_a_range_runs_from_the_door_end(): void
    {
        $this->assertNotNull(CedexLocation::error('RB32', '40'));
        $this->assertNull(CedexLocation::error('RB90', '40'), '9 to 10.');
        $this->assertNotNull(CedexLocation::error('RB09', '40'), '10 to 9 is backwards.');
    }

    public function test_the_face_alone_is_a_location(): void
    {
        foreach (['R', 'd', 'B', 'X'] as $face) {
            $this->assertNull(CedexLocation::error($face, '20'), "{$face} alone is enough.");
            $this->assertTrue(CedexLocation::isFaceOnly($face));
        }
        $this->assertNotNull(CedexLocation::error('Q', '40'), 'Q is not a face.');
        $this->assertNotNull(CedexLocation::error('RB', '40'), 'Two characters are neither.');
        $this->assertNotNull(CedexLocation::error('RB2', '40'));
        $this->assertFalse(CedexLocation::isFaceOnly('RB23'));
    }

    public function test_input_is_tidied_and_the_face_is_read(): void
    {
        $this->assertSame('RB23', CedexLocation::normalise(' rb 23 '));
        $this->assertNull(CedexLocation::error('rb23', '40'));
        $this->assertSame('R', CedexLocation::face('rb23'));
        $this->assertSame('DXXX', CedexLocation::forFace('D'));
        $this->assertNull(CedexLocation::face('Q123'));
    }

    public function test_descriptions_read_plainly(): void
    {
        $this->assertSame('Right side · bottom half · sections 2-3', CedexLocation::describe('RB23'));
        $this->assertSame('Roof · both halves · section 9', CedexLocation::describe('TX9N'));
        $this->assertSame('Floor · right half · sections 8-10', CedexLocation::describe('BR80'));
        $this->assertSame('Left side · all rows · full length', CedexLocation::describe('LXXX'));
        $this->assertSame('Interior', CedexLocation::describe('IXXX'));
        $this->assertNull(CedexLocation::describe('R'));
    }
}
