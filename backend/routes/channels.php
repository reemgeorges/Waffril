<?php

use App\Support\Realtime\ChannelAccess;
use Illuminate\Support\Facades\Broadcast;

/*
| WAFFRLI (2026-11-03) — private channels of the ONE shared Reverb server.
| Names are declared without the `private-` prefix (clients subscribe to
| `private-order.12`, Echo to `Echo.private('order.12')`).
|
| Each auth endpoint authenticates exactly one identity, so the callbacks
| also check the model type:
|   POST /api/v1/customer/broadcasting/auth  (Sanctum `user` token)
|   POST /api/v1/driver/broadcasting/auth    (Sanctum `driver` token)
|   POST /broadcasting/auth                  (Filament `admin_web` session)
|
| The admin.orders / admin.drivers-map patterns MUST stay above admin.{id}:
| the first matching pattern decides.
*/

Broadcast::channel('user.{id}', fn ($user, $id) => ChannelAccess::user($user, $id));

Broadcast::channel('driver.{id}', fn ($driver, $id) => ChannelAccess::driver($driver, $id));

// 2026-12-29: the channel of one device-bound driver session (App\Support\Realtime\DriverChannel).
Broadcast::channel('driver.{id}.{key}', fn ($driver, $id, $key) => ChannelAccess::driver($driver, $id, $key));

Broadcast::channel('order.{id}', fn ($actor, $id) => ChannelAccess::order($actor, $id));

// 2026-12-26 (phase 6): the only channel of the Store Application (POST /api/v1/store/broadcasting/auth).
// Events are addressed account by account, so there is no store or branch channel to subscribe to.
Broadcast::channel('store-account.{id}', fn ($account, $id) => ChannelAccess::storeAccount($account, $id));

Broadcast::channel('admin.orders', fn ($admin) => ChannelAccess::adminOrders($admin));

Broadcast::channel('admin.drivers-map', fn ($admin) => ChannelAccess::adminDriversMap($admin));
Broadcast::channel('admin.activity', fn ($admin) => ChannelAccess::adminActivity($admin));

Broadcast::channel('admin.{id}', fn ($admin, $id) => ChannelAccess::admin($admin, $id));
