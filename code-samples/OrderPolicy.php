<?php

namespace App\Policies;

use App\Enums\OrderStatus;
use App\Models\Admin;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Auth\Access\Response;

class OrderPolicy
{
    /**
     * Determine whether the user can view any orders.
     *
     * Authorization Requirements:
     * - User must be authenticated (Admin, CompanyMember, or Customer).
     *
     * @param  Admin|CompanyMember|Customer|object  $user
     */
    public function viewAny(object $user): Response
    {
        return Response::allow();
    }

    /**
     * Determine whether the user can view the specific order.
     *
     * Authorization Requirements:
     * - Platform Admins are always authorized.
     * - Customers: Must be the owner of the order (`customer_id` matches user ID).
     * - Company Members: Must belong to the vendor company (`company_id` matches order's `company_id`).
     * - All other users are denied access.
     *
     * @param  Admin|CompanyMember|Customer|object  $user
     */
    public function view(object $user, Order $order): Response
    {
        if ($user instanceof Admin) {
            return Response::allow();
        }

        if ($user instanceof Customer && $user->id === $order->customer_id) {
            return Response::allow();
        }

        if ($user instanceof CompanyMember && $user->company_id === $order->company_id) {
            return Response::allow();
        }

        return Response::deny(__('policies.order.view_denied'));
    }

    /**
     * Determine whether the user can create orders.
     *
     * Authorization Requirements:
     * - The user must be an authenticated Customer.
     * - Company Members and unauthenticated guests are denied access.
     *
     * @param  Admin|CompanyMember|Customer|object  $user
     */
    public function create(object $user): Response
    {
        if ($user instanceof Customer) {
            return Response::allow();
        }

        return Response::deny(__('policies.order.create_denied'));
    }

    /**
     * Determine whether the user can validate the order.
     *
     * Authorization Requirements:
     * - Platform Admins are always authorized.
     * - Company Members: Must belong to the vendor company (`company_id` matches order's `company_id`).
     * - Order Status Invariant: The order must currently be in `pending` status.
     *
     * @param  Admin|CompanyMember|Customer|object  $user
     */
    public function validate(object $user, Order $order): Response
    {
        if ($user instanceof Admin) {
            return Response::allow();
        }

        if (! ($user instanceof CompanyMember && $user->company_id === $order->company_id)) {
            return Response::deny(__('policies.order.validate_denied'));
        }

        $status = $order->status instanceof OrderStatus ? $order->status : OrderStatus::tryFrom($order->status);

        if ($status !== OrderStatus::Pending) {
            return Response::deny(__('policies.order.already_processed'));
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can cancel the order.
     *
     * Authorization Requirements:
     * - Platform Admins are always authorized.
     * - The actor must be either the ordering Customer or a Member of the vendor company.
     * - Order Status Invariant: The order must currently be in `pending` status.
     *
     * @param  Admin|CompanyMember|Customer|object  $user
     */
    public function cancel(object $user, Order $order): Response
    {
        if ($user instanceof Admin) {
            return Response::allow();
        }

        $isAuthorized = ($user instanceof Customer && $user->id === $order->customer_id) ||
            ($user instanceof CompanyMember && $user->company_id === $order->company_id);

        if (! $isAuthorized) {
            return Response::deny(__('policies.order.view_denied'));
        }

        $status = $order->status instanceof OrderStatus ? $order->status : OrderStatus::tryFrom($order->status);

        if ($status !== OrderStatus::Pending) {
            return Response::deny(__('policies.order.cancel_denied'));
        }

        return Response::allow();
    }
}
