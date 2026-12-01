"use client"

import { useEffect, useState } from "react"
import { AlertTriangle, CheckCircle2, RefreshCw, XCircle } from "lucide-react"

import { __ } from "@/lib/i18n"
import { apiGet, apiPost } from "@/lib/api"
import { Button } from "@/components/ui/button"
import { Label } from "@/components/ui/label"
import { Separator } from "@/components/ui/separator"
import { Switch } from "@/components/ui/switch"
import { toast } from "@/components/ui/use-toast"

type Status = "ok" | "recommended" | "critical"

interface CheckResult {
  id: string
  area: string
  label: string
  status: Status
  message: string
  fix: string
  action: "" | "migrate" | "test_mail"
}

interface Report {
  checked_at: string
  results: CheckResult[]
  safe_mode: string
  failure_emails: boolean
}

const STATUS = {
  ok: { icon: CheckCircle2, color: "text-green-600", label: "systemStatusOk" },
  recommended: { icon: AlertTriangle, color: "text-amber-500", label: "systemStatusRecommended" },
  critical: { icon: XCircle, color: "text-red-600", label: "systemStatusCritical" },
} as const

export default function SystemStatusPage() {
  const [report, setReport] = useState<Report | null>(null)
  const [busy, setBusy] = useState(true)

  const showError = (err: any) =>
    toast({
      title: __("error"),
      description: err?.message || __("errorOccurred"),
      variant: "destructive",
    })

  const run = async (request: () => Promise<Report>) => {
    setBusy(true)
    try {
      setReport(await request())
    } catch (err: any) {
      showError(err)
    } finally {
      setBusy(false)
    }
  }

  useEffect(() => {
    run(() => apiGet<Report>("/system-status"))
  }, [])

  const sendTestMail = async () => {
    setBusy(true)
    try {
      const response = await apiPost<{ message: string }>("/system-status/test-mail", {})
      toast({ description: response.message })
    } catch (err: any) {
      showError(err)
    } finally {
      setBusy(false)
    }
  }

  const toggleFailureEmails = async (enabled: boolean) => {
    try {
      const response = await apiPost<{ failure_emails: boolean }>("/system-status/notifications", {
        failure_emails: enabled,
      })
      setReport((current) => current && { ...current, failure_emails: response.failure_emails })
    } catch (err: any) {
      showError(err)
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between gap-4">
        <div>
          <h3 className="text-lg font-medium">{__("systemStatus")}</h3>
          <p className="text-sm text-muted-foreground">{__("systemStatusDescription")}</p>
        </div>
        <Button variant="outline" disabled={busy} onClick={() => run(() => apiPost<Report>("/system-status/refresh", {}))}>
          <RefreshCw className={`mr-2 h-4 w-4 ${busy ? "animate-spin" : ""}`} />
          {__("systemStatusRefresh")}
        </Button>
      </div>
      <Separator />

      {!report && (
        <p className="text-sm text-muted-foreground" role="status">
          {busy ? __("systemStatusChecking") : __("systemStatusLoadFailed")}
        </p>
      )}

      {report && (
        <>
          {report.safe_mode && (
            <div role="alert" className="flex gap-3 rounded-lg border border-red-600 p-4 text-sm">
              <XCircle className="h-5 w-5 shrink-0 text-red-600" />
              <p>{report.safe_mode}</p>
            </div>
          )}

          <ul className="divide-y rounded-lg border">
            {report.results.map((result) => {
              const { icon: Icon, color, label } = STATUS[result.status] || STATUS.recommended
              return (
                <li key={result.id} className="flex gap-3 p-4">
                  <Icon className={`mt-0.5 h-5 w-5 shrink-0 ${color}`} role="img" aria-label={__(label)} />
                  <div className="min-w-0 flex-1 space-y-1 text-sm">
                    <p className="font-medium">
                      {result.label}
                      <span className="ml-2 text-xs font-normal text-muted-foreground">{result.area}</span>
                    </p>
                    <p className="break-words text-muted-foreground">{result.message}</p>
                    {result.fix && (
                      <p className="break-words">
                        <span className="font-medium">{__("systemStatusHowToFix")}</span> {result.fix}
                      </p>
                    )}
                    {result.action === "migrate" && (
                      <Button size="sm" disabled={busy} onClick={() => run(() => apiPost<Report>("/system-status/migrate", {}))}>
                        {__("systemStatusRunMigration")}
                      </Button>
                    )}
                    {result.action === "test_mail" && (
                      <Button size="sm" variant="outline" disabled={busy} onClick={sendTestMail}>
                        {__("systemStatusSendTestMail")}
                      </Button>
                    )}
                  </div>
                </li>
              )
            })}
          </ul>

          <p className="text-xs text-muted-foreground">
            {__("systemStatusLastCheck")} {report.checked_at}
          </p>

          <div className="flex flex-row items-center justify-between gap-4 rounded-lg border p-4">
            <div className="space-y-0.5">
              <Label className="text-base" htmlFor="failure-emails">{__("systemStatusFailureEmails")}</Label>
              <p className="text-[0.8rem] text-muted-foreground">{__("systemStatusFailureEmailsDescription")}</p>
            </div>
            <Switch id="failure-emails" checked={report.failure_emails} onCheckedChange={toggleFailureEmails} />
          </div>
        </>
      )}
    </div>
  )
}
