<?php

namespace Tests\Feature;

use App\Models\RequestStatusHistory;
use App\Models\SupplyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonthlySupplyRequestReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_monthly_supply_request_report(): void
    {
        $this->getJson('/api/reports/requests?month=2026-11')
            ->assertUnauthorized();
    }

    public function test_requester_cannot_access_monthly_supply_request_report(): void
    {
        $requester = $this->userWithRole('requester');

        $this->reportAs($requester, '2026-11')
            ->assertForbidden();
    }

    public function test_custodian_can_report_monthly_submissions_and_workflow_activity(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');
        $requester = $this->userWithRole('requester');

        // Submitted and released during November.
        $releasedRequest = $this->createRequest(
            $requester,
            'SIRIS-TEST-RELEASED',
            'released',
            '2026-11-03 09:00:00'
        );

        $this->createHistory(
            $releasedRequest,
            $requester,
            null,
            'pending',
            '2026-11-03 09:00:00'
        );

        $this->createHistory(
            $releasedRequest,
            $custodian,
            'pending',
            'released',
            '2026-11-06 10:00:00'
        );

        // Submitted during November and still pending at report generation.
        $pendingRequest = $this->createRequest(
            $requester,
            'SIRIS-TEST-PENDING',
            'pending',
            '2026-11-20 10:00:00'
        );

        $this->createHistory(
            $pendingRequest,
            $requester,
            null,
            'pending',
            '2026-11-20 10:00:00'
        );

        // Submitted in October, but rejected during November.
        $rejectedRequest = $this->createRequest(
            $requester,
            'SIRIS-TEST-REJECTED',
            'rejected',
            '2026-10-30 10:00:00'
        );

        $this->createHistory(
            $rejectedRequest,
            $requester,
            null,
            'pending',
            '2026-10-30 10:00:00'
        );

        $this->createHistory(
            $rejectedRequest,
            $custodian,
            'pending',
            'rejected',
            '2026-11-08 11:00:00'
        );

        // Submitted in October, returned and resubmitted during November.
        $revisedRequest = $this->createRequest(
            $requester,
            'SIRIS-TEST-REVISION',
            'pending',
            '2026-10-15 10:00:00'
        );

        $this->createHistory(
            $revisedRequest,
            $requester,
            null,
            'pending',
            '2026-10-15 10:00:00'
        );

        $this->createHistory(
            $revisedRequest,
            $custodian,
            'pending',
            'returned_for_revision',
            '2026-11-12 13:00:00'
        );

        $this->createHistory(
            $revisedRequest,
            $requester,
            'returned_for_revision',
            'pending',
            '2026-11-14 09:00:00'
        );

        // December activity must not enter the November report.
        $decemberRequest = $this->createRequest(
            $requester,
            'SIRIS-TEST-DECEMBER',
            'pending',
            '2026-12-01 08:00:00'
        );

        $this->createHistory(
            $decemberRequest,
            $requester,
            null,
            'pending',
            '2026-12-01 08:00:00'
        );

        $response = $this->reportAs($custodian, '2026-11');

        $response
            ->assertOk()
            ->assertJsonPath(
                'message',
                'Monthly supply request report generated successfully.'
            )
            ->assertJsonPath('data.month', '2026-11')
            ->assertJsonPath('data.period_start', '2026-11-01')
            ->assertJsonPath('data.period_end', '2026-11-30');

        // Only the two requests created in November are new submissions.
        $response
            ->assertJsonPath('data.summary.submitted_requests', 2)
            ->assertJsonPath(
                'data.summary.current_status_of_submitted_requests.pending',
                1
            )
            ->assertJsonPath(
                'data.summary.current_status_of_submitted_requests.released',
                1
            )
            ->assertJsonPath(
                'data.summary.current_status_of_submitted_requests.rejected',
                0
            )
            ->assertJsonCount(2, 'data.requests_submitted');

        $response
            ->assertJsonPath(
                'data.requests_submitted.0.request_number',
                'SIRIS-TEST-RELEASED'
            )
            ->assertJsonPath(
                'data.requests_submitted.1.request_number',
                'SIRIS-TEST-PENDING'
            );

        // Six November history events, including two initial submissions.
        $response
            ->assertJsonPath(
                'data.summary.status_history_event_count',
                6
            )
            ->assertJsonPath(
                'data.summary.status_change_count',
                4
            )
            ->assertJsonCount(6, 'data.status_history_events');

        // Four actual workflow transitions occurred during November.
        $response
            ->assertJsonPath(
                'data.summary.workflow_transitions.released',
                1
            )
            ->assertJsonPath(
                'data.summary.workflow_transitions.rejected',
                1
            )
            ->assertJsonPath(
                'data.summary.workflow_transitions.returned_for_revision',
                1
            )
            ->assertJsonPath(
                'data.summary.workflow_transitions.resubmitted_after_revision',
                1
            );

        $response
            ->assertJsonPath(
                'data.status_history_events.0.event_type',
                'submitted'
            )
            ->assertJsonPath(
                'data.status_history_events.1.event_type',
                'released'
            )
            ->assertJsonPath(
                'data.status_history_events.2.event_type',
                'rejected'
            )
            ->assertJsonPath(
                'data.status_history_events.3.event_type',
                'returned_for_revision'
            )
            ->assertJsonPath(
                'data.status_history_events.4.event_type',
                'resubmitted_after_revision'
            );
    }

    public function test_invalid_month_format_is_rejected(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $this->reportAs($custodian, 'November 2026')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['month']);
    }

    public function test_month_without_request_activity_returns_zero_counts(): void
    {
        $custodian = $this->userWithRole('inventory_custodian');

        $this->reportAs($custodian, '2026-09')
            ->assertOk()
            ->assertJsonPath('data.month', '2026-09')
            ->assertJsonPath('data.summary.submitted_requests', 0)
            ->assertJsonPath('data.summary.status_history_event_count', 0)
            ->assertJsonPath('data.summary.status_change_count', 0)
            ->assertJsonPath('data.summary.workflow_transitions.released', 0)
            ->assertJsonPath('data.summary.workflow_transitions.rejected', 0)
            ->assertJsonPath(
                'data.summary.workflow_transitions.returned_for_revision',
                0
            )
            ->assertJsonPath(
                'data.summary.workflow_transitions.resubmitted_after_revision',
                0
            )
            ->assertJsonCount(0, 'data.requests_submitted')
            ->assertJsonCount(0, 'data.status_history_events');
    }

    private function reportAs(User $user, string $month)
    {
        return $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:8080')
            ->getJson('/api/reports/requests?' . http_build_query([
                'month' => $month,
            ]));
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();

        $user->forceFill([
            'role' => $role,
            'is_active' => true,
        ])->save();

        return $user->refresh();
    }

    private function createRequest(
        User $requester,
        string $requestNumber,
        string $status,
        string $createdAt
    ): SupplyRequest {
        $supplyRequest = new SupplyRequest();

        $supplyRequest->request_number = $requestNumber;
        $supplyRequest->requester()->associate($requester);
        $supplyRequest->purpose = 'Monthly report test';
        $supplyRequest->status = $status;
        $supplyRequest->created_at = $createdAt;
        $supplyRequest->updated_at = $createdAt;
        $supplyRequest->save();

        return $supplyRequest->refresh();
    }

    private function createHistory(
        SupplyRequest $supplyRequest,
        User $changedBy,
        ?string $fromStatus,
        string $toStatus,
        string $changedAt
    ): RequestStatusHistory {
        $history = new RequestStatusHistory();

        $history->supplyRequest()->associate($supplyRequest);
        $history->changedBy()->associate($changedBy);
        $history->from_status = $fromStatus;
        $history->to_status = $toStatus;
        $history->remarks = null;
        $history->changed_at = $changedAt;
        $history->save();

        return $history->refresh();
    }
}
