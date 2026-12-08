<?php

namespace Tests\Feature\Institution;

use App\Models\Allocation;
use App\Models\Claim;
use App\Models\ClaimJournal;
use App\Models\Institution;
use App\Models\Program;
use App\Models\ProgramYear;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesInstitutionUser;

class ClaimOutcomeUpdateTest extends TestCase
{
    use RefreshDatabase, CreatesInstitutionUser;

    protected User $institutionUser;
    protected Institution $institution;
    protected Allocation $activeAllocation;
    protected Allocation $inactiveAllocation;
    protected Program $program;
    protected Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        // Disable page existence check for Inertia testing
        config(['inertia.testing.ensure_pages_exist' => false]);

        // Create an Institution User
        $this->institutionUser = $this->createInstitutionUser([
            'disabled'       => false,
            'idir_username'  => null,
            'idir_user_guid' => null,
            'bcsc_username'  => null,
            'bcsc_user_guid' => null,
        ]);

        $this->institution = $this->institutionUser->institution;
        $this->institution->update(['active_status' => true]);

        // Normalize the active allocation and its program year
        $this->activeAllocation = Allocation::where('institution_guid', $this->institution->guid)->first();
        $this->activeAllocation->py->update([
            'start_date'    => '2026-04-01',
            'end_date'      => '2027-03-31',
            'claim_percent' => 10,
            'status'        => 'active',
        ]);
        $this->activeAllocation->update([
            'total_amount' => 100000,
            'status'       => 'active',
        ]);

        // Create an inactive prior program year and allocation for the same institution
        $inactiveProgramYear = ProgramYear::factory()->create([
            'start_date'    => '2025-04-01',
            'end_date'      => '2026-03-31',
            'claim_percent' => 10,
            'status'        => 'inactive',
        ]);

        $this->inactiveAllocation = Allocation::factory()->create([
            'institution_guid'  => $this->institution->guid,
            'program_year_guid' => $inactiveProgramYear->guid,
            'total_amount'      => 100000,
            'status'            => 'inactive',
        ]);

        // Create an active program and a student for test claims
        $this->program = Program::factory()->create([
            'institution_guid' => $this->institution->guid,
            'active_status'    => true,
        ]);
        $this->student = Student::factory()->create();
    }

    private function createClaim(
        Allocation $allocation,
        string $claimStatus = 'Claimed',
        ?string $outcomeStatus = null,
        ?string $outcomeDate = null
    ): Claim {
        return Claim::factory()->create([
            'institution_guid'               => $this->institution->guid,
            'allocation_guid'                => $allocation->guid,
            'program_guid'                   => $this->program->guid,
            'student_guid'                   => $this->student->guid,
            'sin'                            => '254825474',
            'first_name'                     => 'Test',
            'last_name'                      => 'Student',
            'dob'                            => '1995-05-15',
            'email'                          => 'student@example.com',
            'city'                           => 'Victoria',
            'zip_code'                       => 'V8W1P6',
            'claim_status'                   => $claimStatus,
            'program_fee'                    => $claimStatus === 'Claimed' ? 2000 : 0,
            'registration_fee'               => $claimStatus === 'Claimed' ? 100 : 0,
            'materials_fee'                  => $claimStatus === 'Claimed' ? 50 : 0,
            'correction_amount'              => 0,
            'total_claim_amount'             => $claimStatus === 'Claimed' ? 2150 : 0,
            'estimated_hold_amount'          => 2150,
            'claim_percent'                  => 10,
            'stable_enrolment_date'          => '2025-09-15',
            'expected_stable_enrolment_date' => '2025-09-15',
            'expected_completion_date'       => '2026-03-01',
            'expiry_date'                    => '2026-03-31',
            'claimed_date'                   => $claimStatus === 'Claimed' ? '2025-05-01' : null,
            'claimed_by_user_guid'           => $claimStatus === 'Claimed' ? $this->institutionUser->guid : null,
            'fifty_two_week_affirmation'     => true,
            'agreement_confirmed'            => true,
            'registration_confirmed'         => true,
            'outcome_effective_date'         => $outcomeDate,
            'outcome_status'                 => $outcomeStatus,
            'process_feedback'               => null,
        ]);
    }

    private function institutionClaimPayload(
        Claim $claim,
        ?string $outcomeStatus,
        ?string $outcomeDate,
        string $claimStatus = 'Claimed'
    ): array {
        return [
            'id'                             => $claim->id,
            'guid'                           => $claim->guid,
            'allocation_guid'                => $claim->allocation_guid,
            'program_guid'                   => $this->program->guid,
            'claim_status'                   => $claimStatus,
            'registration_fee'               => 100,
            'materials_fee'                  => 50,
            'program_fee'                    => 2000,
            'correction_amount'              => 0,
            'estimated_hold_amount'          => 2150,
            'total_claim_amount'             => 2150,
            'claim_percent'                  => 10,
            'stable_enrolment_date'          => '2025-09-15',
            'expected_stable_enrolment_date' => '2025-09-15',
            'expected_completion_date'       => '2026-03-01',
            'expiry_date'                    => '2026-03-31',
            'fifty_two_week_affirmation'     => true,
            'agreement_confirmed'            => true,
            'registration_confirmed'         => true,
            'outcome_status'                 => $outcomeStatus,
            'outcome_effective_date'         => $outcomeDate,
        ];
    }

    public function test_rejects_incomplete_outcome_fields_when_already_claimed(): void
    {
        // Create an already Claimed record under an inactive allocation with no outcome fields yet.
        $claim = $this->createClaim($this->inactiveAllocation);

        $invalidCases = [
            ['Completed', null, ['outcome_effective_date']],
            [null, '2026-06-30', ['outcome_status']],
            [null, null, ['outcome_effective_date', 'outcome_status']],
        ];

        // Each incomplete submission should fail validation.
        foreach ($invalidCases as [$outcomeStatus, $outcomeDate, $expectedErrors]) {
            $response = $this->actingAs($this->institutionUser)->put(
                route('institution.claims.update'),
                $this->institutionClaimPayload($claim, $outcomeStatus, $outcomeDate)
            );

            $response->assertSessionHasErrors($expectedErrors);

            $this->assertDatabaseHas('claims', [
                'id'                     => $claim->id,
                'claim_status'           => 'Claimed',
                'outcome_status'         => null,
                'outcome_effective_date' => null,
            ]);
            $this->assertEquals(2000, $claim->fresh()->program_fee);
            $this->assertDatabaseCount('claim_journals', 0);
        }
    }

    public function test_accepts_paired_outcome_fields_under_inactive_allocation(): void
    {
        // Create an already Claimed record under an inactive allocation.
        $claim = $this->createClaim($this->inactiveAllocation);

        // Submit both outcome_status and outcome_effective_date together.
        $response = $this->actingAs($this->institutionUser)->put(
            route('institution.claims.update'),
            $this->institutionClaimPayload($claim, 'Completed', '2026-06-30')
        );

        // Expect no validation errors.
        $response->assertRedirect(route('institution.claims.index'));
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('claims', [
            'id'                     => $claim->id,
            'claim_status'           => 'Claimed',
            'outcome_status'         => 'Completed',
            'outcome_effective_date' => '2026-06-30',
        ]);

        $this->assertDatabaseCount('claim_journals', 1);
        $journal = ClaimJournal::where('claim_id', $claim->id)->first();
        $this->assertSame('Claimed', $journal->old_values['claim_status']);
        $this->assertSame('Claimed', $journal->new_values['claim_status']);
    }

    public function test_completing_partial_outcome_under_inactive_allocation_stays_claimed(): void
    {
        // Create a Claimed record under an inactive allocation with only outcome_status populated.
        $claim = $this->createClaim($this->inactiveAllocation, 'Claimed', 'Completed', null);

        // Complete the outcome by providing both outcome_status and outcome_effective_date.
        $response = $this->actingAs($this->institutionUser)->put(
            route('institution.claims.update'),
            $this->institutionClaimPayload($claim, 'Completed', '2026-06-30')
        );

        $response->assertRedirect(route('institution.claims.index'));
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('claims', [
            'id'                     => $claim->id,
            'claim_status'           => 'Claimed',
            'outcome_status'         => 'Completed',
            'outcome_effective_date' => '2026-06-30',
        ]);

        $this->assertDatabaseCount('claim_journals', 1);
        $journal = ClaimJournal::where('claim_id', $claim->id)->first();
        $this->assertSame('Claimed', $journal->new_values['claim_status']);
    }

    public function test_institution_cannot_change_claimed_status_to_other_statuses(): void
    {
        // Create a Claimed record under an inactive allocation.
        $claim = $this->createClaim($this->inactiveAllocation);

        // Change claim_status to any non-Claimed status as an Institution User.
        foreach (['Cancelled', 'Draft', 'Hold', 'Expired'] as $attemptedStatus) {
            $response = $this->actingAs($this->institutionUser)->put(
                route('institution.claims.update'),
                $this->institutionClaimPayload($claim, null, null, $attemptedStatus)
            );

            // Authorization rejects the request with 403.
            $response->assertForbidden();

            $this->assertDatabaseHas('claims', [
                'id'           => $claim->id,
                'claim_status' => 'Claimed',
            ]);
            $this->assertEquals(2000, $claim->fresh()->program_fee);
            $this->assertEquals(2150, $claim->fresh()->total_claim_amount);
            $this->assertDatabaseCount('claim_journals', 0);
        }
    }
}