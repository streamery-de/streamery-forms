"use client"

import { __ } from "@/lib/i18n";
import { useState, useEffect } from "react"

import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select"
import { Switch } from "@/components/ui/switch"
import { toast } from "@/components/ui/use-toast"
import { apiGet, apiPost } from "@/lib/api"

type DeliveryMode = "auto" | "background" | "sync"
/** What "auto" resolves to on this site. */
type EffectiveDeliveryMode = Exclude<DeliveryMode, "auto">

export function GeneralForm() {
  const [debugEnabled, setDebugEnabled] = useState(false)
  const [debugLoading, setDebugLoading] = useState(true)
  const [debugSaving, setDebugSaving] = useState(false)

  const [adminBarEnabled, setAdminBarEnabled] = useState(false)
  const [adminBarLoading, setAdminBarLoading] = useState(true)
  const [adminBarSaving, setAdminBarSaving] = useState(false)

  const [deliveryMode, setDeliveryMode] = useState<DeliveryMode>("auto")
  const [deliveryEffective, setDeliveryEffective] = useState<EffectiveDeliveryMode>("background")
  const [deliveryLoading, setDeliveryLoading] = useState(true)
  const [deliverySaving, setDeliverySaving] = useState(false)

  const [detailDays, setDetailDays] = useState("30")
  const [detailLoading, setDetailLoading] = useState(true)
  const [detailSaving, setDetailSaving] = useState(false)

  const [entryDays, setEntryDays] = useState("")
  const [entryDaysSaved, setEntryDaysSaved] = useState("")
  const [entrySuggested, setEntrySuggested] = useState(365)
  const [entryLoading, setEntryLoading] = useState(true)
  const [entrySaving, setEntrySaving] = useState(false)

  useEffect(() => {
    loadEntryDays()
    loadDetailDays()
    loadDebugStatus()
    loadAdminBarStatus()
    loadDeliveryMode()
  }, [])

  const loadDeliveryMode = async () => {
    try {
      setDeliveryLoading(true)
      const response = await apiGet<{ mode: DeliveryMode; effective: EffectiveDeliveryMode }>("/settings/delivery-mode")
      if (response.mode) {
        setDeliveryMode(response.mode)
        setDeliveryEffective(response.effective)
      }
    } catch (err: any) {
      console.error("Failed to load delivery mode:", err)
    } finally {
      setDeliveryLoading(false)
    }
  }

  const handleDeliveryModeChange = async (mode: string) => {
    try {
      setDeliverySaving(true)
      const response = await apiPost<{ mode: DeliveryMode; effective: EffectiveDeliveryMode; message: string }>(
        "/settings/delivery-mode",
        { mode }
      )
      setDeliveryMode(response.mode)
      setDeliveryEffective(response.effective)
      toast({
        title: __("settingsSaved"),
        description: response.message || __("deliveryModeSaved"),
      })
    } catch (err: any) {
      toast({
        title: __("error"),
        description: err.message || __("errorOccurred"),
        variant: "destructive",
      })
    } finally {
      setDeliverySaving(false)
    }
  }

  const loadEntryDays = async () => {
    try {
      setEntryLoading(true)
      const response = await apiGet<{ days: number; suggested: number }>("/settings/entry-retention")
      if (response.days !== undefined) {
        setEntryDays(String(response.days))
        setEntryDaysSaved(String(response.days))
      }
      if (response.suggested) {
        setEntrySuggested(response.suggested)
      }
    } catch (err: any) {
      console.error("Failed to load entry retention:", err)
    } finally {
      setEntryLoading(false)
    }
  }

  const saveEntryDays = async () => {
    try {
      setEntrySaving(true)
      const response = await apiPost<{ days: number; message: string }>("/settings/entry-retention", {
        days: entryDays.trim() === "" ? 0 : Number(entryDays),
      })
      setEntryDays(String(response.days))
      setEntryDaysSaved(String(response.days))
      toast({
        title: __("settingsSaved"),
        description: response.message || __("deliveryDetailsSaved"),
      })
    } catch (err: any) {
      toast({
        title: __("error"),
        description: err.message || __("errorOccurred"),
        variant: "destructive",
      })
    } finally {
      setEntrySaving(false)
    }
  }

  const loadDetailDays = async () => {
    try {
      setDetailLoading(true)
      const response = await apiGet<{ days: number }>("/settings/delivery-details")
      if (response.days !== undefined) {
        setDetailDays(String(response.days))
      }
    } catch (err: any) {
      console.error("Failed to load delivery detail retention:", err)
    } finally {
      setDetailLoading(false)
    }
  }

  const handleDetailDaysChange = async (days: string) => {
    try {
      setDetailSaving(true)
      const response = await apiPost<{ days: number; message: string }>("/settings/delivery-details", {
        days: Number(days),
      })
      setDetailDays(String(response.days))
      toast({
        title: __("settingsSaved"),
        description: response.message || __("deliveryDetailsSaved"),
      })
    } catch (err: any) {
      toast({
        title: __("error"),
        description: err.message || __("errorOccurred"),
        variant: "destructive",
      })
    } finally {
      setDetailSaving(false)
    }
  }

  const loadDebugStatus = async () => {
    try {
      setDebugLoading(true)
      const response = await apiGet<{ enabled: boolean }>("/settings/debug")
      if (response.enabled !== undefined) {
        setDebugEnabled(response.enabled)
      }
    } catch (err: any) {
      console.error("Failed to load debug status:", err)
    } finally {
      setDebugLoading(false)
    }
  }

  const handleDebugToggle = async (enabled: boolean) => {
    try {
      setDebugSaving(true)
      const response = await apiPost<{ enabled: boolean; message: string }>("/settings/debug", {
        enabled,
      })
      setDebugEnabled(response.enabled)
      toast({
        title: __("settingsSaved"),
        description: response.message || (enabled ? __("debugModeEnabled") : __("debugModeDisabled")),
      })
    } catch (err: any) {
      toast({
        title: __("error"),
        description: err.message || __("errorOccurred"),
        variant: "destructive",
      })
    } finally {
      setDebugSaving(false)
    }
  }

  const loadAdminBarStatus = async () => {
    try {
      setAdminBarLoading(true)
      const response = await apiGet<{ enabled: boolean }>("/settings/admin-bar")
      if (response.enabled !== undefined) {
        setAdminBarEnabled(response.enabled)
      }
    } catch (err: any) {
      console.error("Failed to load admin bar status:", err)
    } finally {
      setAdminBarLoading(false)
    }
  }

  const handleAdminBarToggle = async (enabled: boolean) => {
    try {
      setAdminBarSaving(true)
      const response = await apiPost<{ enabled: boolean; message: string }>("/settings/admin-bar", {
        enabled,
      })
      setAdminBarEnabled(response.enabled)
      toast({
        title: __("settingsSaved"),
        description: enabled ? __("adminBarMenuEnabled") : __("adminBarMenuDisabled"),
      })
    } catch (err: any) {
      toast({
        title: __("error"),
        description: err.message || __("errorOccurred"),
        variant: "destructive",
      })
    } finally {
      setAdminBarSaving(false)
    }
  }

  return (
    <div className="space-y-8">
      <div className="flex flex-row items-center justify-between gap-4 rounded-lg border p-4">
        <div className="space-y-0.5">
          <Label className="text-base" htmlFor="entry-retention">{__('entryRetention', 'Delete entries after')}</Label>
          <p className="text-[0.8rem] text-muted-foreground">
            {__('entryRetentionDescription', 'Days after which a daily job permanently deletes entries, with their deliveries and mail logs, for all forms without a period of their own (Form settings > Privacy). 0 keeps entries forever. Suggested: %d days.').replace('%d', String(entrySuggested))}
          </p>
        </div>
        <div className="flex shrink-0 items-center gap-2">
          <Input
            id="entry-retention"
            type="number"
            min={0}
            max={3650}
            className="w-28"
            value={entryDays}
            onChange={(e) => setEntryDays(e.target.value)}
            disabled={entryLoading || entrySaving}
          />
          <Button
            type="button"
            variant="outline"
            onClick={saveEntryDays}
            disabled={entryLoading || entrySaving || entryDays === entryDaysSaved}
          >
            {__('save', 'Save')}
          </Button>
        </div>
      </div>

      <div className="flex flex-row items-center justify-between gap-4 rounded-lg border p-4">
        <div className="space-y-0.5">
          <Label className="text-base" htmlFor="delivery-mode">{__('deliveryMode')}</Label>
          <p className="text-[0.8rem] text-muted-foreground">
            {__('deliveryModeDescription')}
          </p>
          {deliveryMode === "auto" && !deliveryLoading && (
            <p className="text-[0.8rem] text-muted-foreground">
              {deliveryEffective === "sync" ? __('deliveryModeAutoSync') : __('deliveryModeAutoBackground')}
            </p>
          )}
        </div>
        <Select
          value={deliveryMode}
          onValueChange={handleDeliveryModeChange}
          disabled={deliveryLoading || deliverySaving}
        >
          <SelectTrigger id="delivery-mode" className="w-56 shrink-0">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="auto">{__('deliveryModeAuto')}</SelectItem>
            <SelectItem value="background">{__('deliveryModeBackground')}</SelectItem>
            <SelectItem value="sync">{__('deliveryModeSync')}</SelectItem>
          </SelectContent>
        </Select>
      </div>

      <div className="flex flex-row items-center justify-between gap-4 rounded-lg border p-4">
        <div className="space-y-0.5">
          <Label className="text-base" htmlFor="delivery-details">{__('deliveryDetails')}</Label>
          <p className="text-[0.8rem] text-muted-foreground">
            {__('deliveryDetailsDescription')}
          </p>
        </div>
        <Select
          value={detailDays}
          onValueChange={handleDetailDaysChange}
          disabled={detailLoading || detailSaving}
        >
          <SelectTrigger id="delivery-details" className="w-56 shrink-0">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="0">{__('deliveryDetailsNone')}</SelectItem>
            {["7", "30", "90"].map((days) => (
              <SelectItem key={days} value={days}>
                {__('deliveryDetailsDays').replace("%s", days)}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      <div className="flex flex-row items-center justify-between rounded-lg border p-4">
        <div className="space-y-0.5">
          <Label className="text-base">{__('debugMode')}</Label>
          <p className="text-[0.8rem] text-muted-foreground">
            {__('debugModeDescription')}
          </p>
        </div>
        <Switch
          checked={debugEnabled}
          onCheckedChange={handleDebugToggle}
          disabled={debugLoading || debugSaving}
        />
      </div>

      <div className="flex flex-row items-center justify-between rounded-lg border p-4">
        <div className="space-y-0.5">
          <Label className="text-base">{__('adminBarMenu')}</Label>
          <p className="text-[0.8rem] text-muted-foreground">
            {__('adminBarMenuDescription')}
          </p>
        </div>
        <Switch
          checked={adminBarEnabled}
          onCheckedChange={handleAdminBarToggle}
          disabled={adminBarLoading || adminBarSaving}
        />
      </div>
    </div>
  )
}
