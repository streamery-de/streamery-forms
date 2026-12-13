import { useState } from "react"
import format from "date-fns/format"
import {
  Ban,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  Clock,
  Loader2,
  RotateCw,
  SkipForward,
  XCircle,
} from "lucide-react"

import { Button } from "@/components/ui/button"
import { Delivery, DeliveryAttempt, DeliveryStatus, useDeliveries } from "@/hooks/useDeliveries"
import { __ } from "@/lib/i18n"
import { cn } from "@/lib/utils"

const STATUS: Record<DeliveryStatus, { icon: typeof Clock; color: string; label: string }> = {
  pending: { icon: Clock, color: "text-amber-600", label: "deliveryStatusPending" },
  running: { icon: Loader2, color: "text-blue-600", label: "deliveryStatusRunning" },
  success: { icon: CheckCircle2, color: "text-green-600", label: "deliveryStatusSuccess" },
  failed: { icon: XCircle, color: "text-red-600", label: "deliveryStatusFailed" },
  skipped: { icon: SkipForward, color: "text-muted-foreground", label: "deliveryStatusSkipped" },
  cancelled: { icon: Ban, color: "text-muted-foreground", label: "deliveryStatusCancelled" },
}

const REASONS: Record<string, string> = {
  conditional_not_met: "deliverySkippedCondition",
  feed_deleted: "deliveryCancelledFeedDeleted",
  feed_inactive: "deliveryCancelledFeedInactive",
  entry_deleted: "deliveryCancelledEntryDeleted",
}

const DISPATCHES: Record<string, string> = {
  inline: "deliveryDispatchInline",
  loopback: "deliveryDispatchLoopback",
  queue: "deliveryDispatchQueue",
  sync: "deliveryDispatchSync",
  manual: "deliveryDispatchManual",
}

/** Translates a known code via its strings key; unknown codes are shown as they are. */
const translate = (keys: Record<string, string>, code: string) => (keys[code] ? __(keys[code]) : code)

const formatTime = (iso: string | null, pattern = "Pp") => (iso ? format(new Date(iso), pattern) : "")

/** The one line under the feed name: what happened, or what happens next. */
function summary(delivery: Delivery): string {
  const parts: string[] = [__(STATUS[delivery.status]?.label || delivery.status)]
  const last = delivery.attempts_log[delivery.attempts_log.length - 1]

  if (delivery.status === "skipped") {
    if (delivery.skip_reason) parts.push(translate(REASONS, delivery.skip_reason))
    return parts.join(" · ")
  }

  if (delivery.last_code) {
    parts.push(translate(REASONS, delivery.last_code))
  }
  if (delivery.status === "success" && last) {
    parts.push(`${last.duration_ms} ms`)
  }
  if (delivery.attempts > 0) {
    parts.push(
      __("deliveryAttemptsCount")
        .replace("%1$s", String(delivery.attempts))
        .replace("%2$s", String(delivery.max_attempts))
    )
  }
  if (delivery.next_attempt_at && delivery.attempts > 0) {
    parts.push(__("deliveryNextAttempt").replace("%s", formatTime(delivery.next_attempt_at)))
  }
  if (delivery.recipient_rejected) {
    parts.push(__("deliveryRecipientRejected", "Recipient of the page rejected (invalid key)"))
  }

  return parts.join(" · ")
}

function Json({ title, value }: { title: string; value: unknown }) {
  if (value == null || (typeof value === "object" && Object.keys(value as object).length === 0)) {
    return null
  }

  return (
    <div className="mt-2">
      <div className="text-xs font-medium">{title}</div>
      <pre className="mt-1 max-h-64 overflow-auto whitespace-pre-wrap break-all rounded bg-muted p-2 text-xs">
        {JSON.stringify(value, null, 2)}
      </pre>
    </div>
  )
}

function Attempt({ attempt }: { attempt: DeliveryAttempt }) {
  const meta = [
    formatTime(attempt.started_at, "PPpp"),
    attempt.dispatch && translate(DISPATCHES, attempt.dispatch),
    `${attempt.duration_ms} ms`,
  ].filter(Boolean)

  return (
    <li className="relative pl-4">
      <span
        className={cn(
          "absolute -left-[5px] top-1.5 h-2.5 w-2.5 rounded-full",
          attempt.success ? "bg-green-600" : "bg-red-600"
        )}
      />
      <div className="text-xs font-semibold">
        {__("deliveryAttemptNumber").replace("%s", String(attempt.attempt))}
        {attempt.code ? ` · ${attempt.code}` : ""}
      </div>
      <div className="text-xs text-muted-foreground">{meta.join(" · ")}</div>
      {attempt.error && <div className="mt-1 break-words text-xs text-red-600">{attempt.error}</div>}
      <Json title={__("deliveryRequest")} value={attempt.request} />
      <Json title={__("deliveryResponse")} value={attempt.response} />
    </li>
  )
}

interface DeliveriesPanelProps {
  entryId: number
  /** Reloads the deliveries when it changes. */
  refreshToken: unknown
  /** Called after "send again", so the list can update its warning symbols. */
  onChanged?: () => void
}

export function DeliveriesPanel({ entryId, refreshToken, onChanged }: DeliveriesPanelProps) {
  const { deliveries, loadFailed, retrying, retry, retryAllFailed } = useDeliveries(entryId, refreshToken)
  const [open, setOpen] = useState<number[]>([])
  const [retryError, setRetryError] = useState("")

  const failed = deliveries.filter((delivery) => delivery.status === "failed" && delivery.can_retry)

  const send = async (action: () => Promise<void>) => {
    setRetryError("")
    try {
      await action()
      onChanged?.()
    } catch (err) {
      setRetryError(err instanceof Error ? err.message : __("deliveryRetryError"))
    }
  }

  if (deliveries.length === 0) {
    return loadFailed ? (
      <div className="border-t p-4 text-xs text-red-600">{__("deliveryLoadError")}</div>
    ) : null
  }

  return (
    <section className="border-t p-4">
      <div className="mb-2 flex items-center justify-between gap-2">
        <h2 className="text-sm font-semibold">{__("deliveries")}</h2>
        {failed.length > 0 && (
          <Button variant="outline" size="sm" disabled={retrying !== null} onClick={() => send(retryAllFailed)}>
            <RotateCw className={cn("mr-2 h-3.5 w-3.5", retrying === "all" && "animate-spin")} />
            {retrying === "all" ? __("deliveryRetrying") : __("deliveryRetryAllFailed")}
          </Button>
        )}
      </div>
      {retryError && (
        <div role="alert" className="mb-2 text-xs text-red-600">{retryError}</div>
      )}
      <ul className="flex flex-col gap-2">
        {deliveries.map((delivery) => {
          const status = STATUS[delivery.status] || STATUS.pending
          const Icon = status.icon
          const isOpen = open.includes(delivery.id)
          const Chevron = isOpen ? ChevronDown : ChevronRight
          const hasDetails = delivery.attempts_log.some((a) => a.request !== undefined)

          return (
            <li key={delivery.id} className="rounded-lg border">
              <div className="flex items-start gap-2 p-2">
                <button
                  type="button"
                  className="flex min-w-0 flex-1 items-start gap-2 text-left"
                  aria-expanded={isOpen}
                  onClick={() =>
                    setOpen(isOpen ? open.filter((id) => id !== delivery.id) : [...open, delivery.id])
                  }
                >
                  <Chevron className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                  <Icon
                    className={cn(
                      "mt-0.5 h-4 w-4 shrink-0",
                      status.color,
                      delivery.status === "running" && "animate-spin"
                    )}
                  />
                  <span className="min-w-0">
                    <span className="block truncate font-medium">
                      {delivery.feed_name || delivery.provider_type}
                      <span className="ml-2 text-xs font-normal text-muted-foreground">
                        {delivery.provider_type}
                      </span>
                    </span>
                    <span className="block text-xs text-muted-foreground">{summary(delivery)}</span>
                    {delivery.last_error && (delivery.status === "failed" || delivery.status === "pending") && (
                      <span className="block break-words text-xs text-red-600">{delivery.last_error}</span>
                    )}
                  </span>
                </button>
                {delivery.can_retry && (
                  <Button variant="ghost" size="sm" disabled={retrying !== null} onClick={() => send(() => retry(delivery.id))}>
                    <RotateCw className={cn("mr-2 h-3.5 w-3.5", retrying === delivery.id && "animate-spin")} />
                    {retrying === delivery.id ? __("deliveryRetrying") : __("deliveryRetry")}
                  </Button>
                )}
              </div>
              {isOpen && (
                <div className="border-t p-3 pl-5">
                  {delivery.attempts_log.length === 0 ? (
                    <div className="text-xs text-muted-foreground">{__("deliveryNoAttempts")}</div>
                  ) : (
                    <>
                      <ol className="flex flex-col gap-4 border-l">
                        {delivery.attempts_log.map((attempt) => (
                          <Attempt key={attempt.id} attempt={attempt} />
                        ))}
                      </ol>
                      {!hasDetails && (
                        <div className="mt-3 text-xs text-muted-foreground">{__("deliveryDetailsRestricted")}</div>
                      )}
                    </>
                  )}
                </div>
              )}
            </li>
          )
        })}
      </ul>
    </section>
  )
}
