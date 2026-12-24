<?php

namespace App\Http\Controllers\Store;

use App\Exceptions\BusinessRuleException;
use App\Http\Requests\Model\Driver\DriverNotificationReadRequest;
use App\Http\Resources\Model\StoreApp\StoreNotificationResource;
use Illuminate\Http\Request;

/**
 * WAFFRLI Store Application (2026-12-26, phase 6) — the signed-in account's
 * stored notifications. Marking one read never changes an order or resolves
 * an operational alert.
 */
class StoreNotificationController extends StoreController
{
    public function index(Request $request)
    {
        return $this->respond(function () use ($request) {
            $account = $this->account($request);
            $page = ($request->boolean('unread') ? $account->unreadNotifications() : $account->notifications())->paginate($this->perPage($request));

            return [
                'notifications' => StoreNotificationResource::collection($page->getCollection()),
                'unread_count' => $account->unreadNotifications()->count(),
                'pagination' => $this->pagination($page),
            ];
        });
    }

    public function markRead(Request $request, string $notification)
    {
        return $this->respond(function () use ($request, $notification) {
            $model = $this->account($request)->notifications()->whereKey($notification)->first();
            if ($model === null) {
                throw new BusinessRuleException(__('fulfilment.errors.notification_not_found'), 404, errorCode: 'notification_not_found');
            }
            $model->markAsRead();

            return ['message' => __('fulfilment.messages.notification_read'), 'notification' => StoreNotificationResource::make($model->fresh())];
        });
    }

    public function markManyRead(DriverNotificationReadRequest $request)
    {
        return $this->respond(function () use ($request) {
            $count = $this->account($request)->unreadNotifications()
                ->when($request->filled('ids'), fn ($query) => $query->whereIn('id', $request->input('ids')))
                ->update(['read_at' => now()]);

            return ['message' => __('fulfilment.messages.notifications_read', ['count' => $count]), 'marked' => $count];
        });
    }
}
