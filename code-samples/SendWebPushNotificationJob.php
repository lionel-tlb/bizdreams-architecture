<?php

namespace App\Jobs;

use App\Enums\UserType;
use App\Models\Admin;
use App\Models\CompanyMember;
use App\Models\Customer;
use App\Models\Notification as NotificationModel;
use App\Notifications\BizDreamsWebPushNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;

class SendWebPushNotificationJob implements ShouldQueue
{
    use Queueable;

    /**
     * In-request cache of decoded frontend JSON notification catalogs per locale.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $jsonCatalogCache = [];

    /**
     * Create a new queued Web Push delivery job for a persisted notification.
     */
    public function __construct(public string $notificationId) {}

    /**
     * Deliver localized Web Push notifications to each subscribed recipient.
     */
    public function handle(): void
    {
        if (empty(config('webpush.vapid.public_key')) || empty(config('webpush.vapid.private_key'))) {
            return;
        }

        $notification = NotificationModel::with('recievers.receiver')->find($this->notificationId);
        if (! $notification) {
            return;
        }

        $params = is_array($notification->params) ? $notification->params : [];
        $payload = is_array($notification->payload) ? $notification->payload : [];

        foreach ($notification->recievers as $recieverPivot) {
            $user = $recieverPivot->receiver;
            if (! ($user instanceof Customer || $user instanceof CompanyMember || $user instanceof Admin)) {
                continue;
            }

            if (! method_exists($user, 'pushSubscriptions') || ! $user->pushSubscriptions()->exists()) {
                continue;
            }

            $locale = in_array($user->locale ?? null, ['en', 'fr'], true)
                ? (string) $user->locale
                : (string) config('app.locale', 'fr');

            $title = $this->translateText((string) $notification->title, $params, $locale);
            $body = $this->translateText((string) ($notification->body ?? ''), $params, $locale);
            $url = $this->resolveTargetUrl($payload, $user);

            rescue(function () use ($user, $title, $body, $url): void {
                $user->notifyNow(new BizDreamsWebPushNotification(
                    title: $title !== '' ? $title : 'BizDreams',
                    body: $body,
                    url: $url,
                ));
            }, null, false);
        }
    }

    /**
     * Translate notification keys coming from either `notifications:key` JSON or PHP lang files.
     *
     * @param  array<string, mixed>  $params
     */
    public function translateText(string $raw, array $params, string $locale): string
    {
        if ($raw === '') {
            return '';
        }

        $text = $raw;

        if (str_starts_with($raw, 'notifications:')) {
            $key = substr($raw, strlen('notifications:'));
            $jsonCatalog = $this->loadJsonCatalog($locale);
            $fromJson = Arr::get($jsonCatalog, $key);

            if (is_string($fromJson) && $fromJson !== '') {
                $text = $fromJson;
            } elseif (Lang::has("notifications.{$key}", $locale)) {
                return (string) Lang::get("notifications.{$key}", $params, $locale);
            }
        } elseif (Lang::has($raw, $locale)) {
            return (string) Lang::get($raw, $params, $locale);
        }

        foreach ($params as $paramKey => $paramValue) {
            $scalar = is_scalar($paramValue) ? (string) $paramValue : '';
            $text = str_replace(
                ["{{{$paramKey}}}", ":{$paramKey}"],
                [$scalar, $scalar],
                $text
            );
        }

        return $text;
    }

    /**
     * Pick the first link inside notification payload or fall back to the user's dashboard URL.
     *
     * @param  array<int, array<string, mixed>>  $payload
     */
    private function resolveTargetUrl(array $payload, Customer|CompanyMember|Admin $user): string
    {
        foreach ($payload as $item) {
            if (($item['type'] ?? null) === 'link' && ! empty($item['value'])) {
                return (string) $item['value'];
            }
        }

        $linkRole = UserType::fromModel($user)->linkValue();

        return match ($linkRole) {
            'customer' => '/bizspace/customer/notifications',
            'company' => '/bizspace/company/notifications',
            'admin' => '/bizspace/admin/notifications',
            default => '/',
        };
    }

    /**
     * Load and memoize the JSON notification catalog for the requested locale.
     *
     * @return array<string, mixed>
     */
    private function loadJsonCatalog(string $locale): array
    {
        if (isset(static::$jsonCatalogCache[$locale])) {
            return static::$jsonCatalogCache[$locale];
        }

        $path = resource_path("js/i18n/{$locale}/notifications.json");
        if (! is_file($path)) {
            return static::$jsonCatalogCache[$locale] = [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return static::$jsonCatalogCache[$locale] = is_array($decoded) ? $decoded : [];
    }
}
