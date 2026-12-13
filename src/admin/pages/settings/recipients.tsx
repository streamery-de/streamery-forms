"use client"

/**
 * Recipient list: addresses forms may send to besides the address of an
 * e-mail provider, e.g. contact persons per page (see Core\Recipients).
 * Forms only store the key; the address is looked up on the server.
 */
import { __ } from "@/lib/i18n"
import { useEffect, useState } from "react"
import { Separator } from "@/components/ui/separator"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { toast } from "@/components/ui/use-toast"
import { apiGet, apiPost } from "@/lib/api"
import { Plus, Trash2 } from "lucide-react"

type Row = { ref: string; label: string; email: string }
type FilterRow = Row & { source: string }

const emptyRow = (): Row => ({ ref: "", label: "", email: "" })

export default function RecipientsPage() {
  const [rows, setRows] = useState<Row[]>([])
  const [fromFilter, setFromFilter] = useState<FilterRow[]>([])
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    apiGet<{ recipients: Row[]; from_filter: FilterRow[] }>("/settings/recipients")
      .then((response) => {
        setRows(Array.isArray(response.recipients) ? response.recipients : [])
        setFromFilter(Array.isArray(response.from_filter) ? response.from_filter : [])
      })
      .catch((err: Error) => {
        toast({ title: __("error"), description: err.message, variant: "destructive" })
      })
      .finally(() => setLoading(false))
  }, [])

  const update = (index: number, patch: Partial<Row>) => {
    setRows((current) => current.map((row, i) => (i === index ? { ...row, ...patch } : row)))
  }

  const save = async () => {
    try {
      setSaving(true)
      const response = await apiPost<{ recipients: Row[]; message: string }>("/settings/recipients", {
        recipients: rows,
      })
      setRows(response.recipients)
      toast({ title: __("settingsSaved"), description: response.message })
    } catch (err: any) {
      toast({
        title: __("error"),
        description: err.message || __("errorOccurred"),
        variant: "destructive",
      })
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="space-y-6">
      <div>
        <h3 className="text-lg font-medium">{__("recipientsTitle", "Recipients")}</h3>
        <p className="text-sm text-muted-foreground">
          {__(
            "recipientsDescription",
            "Addresses a form can send its notifications to, e.g. the contact person of a page. Pick one per form under Form settings > Recipient. Visitors cannot enter an address of their own: forms only carry the key, signed for the form."
          )}
        </p>
      </div>
      <Separator />

      <div className="space-y-3">
        <div className="hidden grid-cols-[1fr_1.4fr_1fr_auto] gap-2 text-sm font-medium md:grid">
          <Label>{__("recipientLabel", "Name")}</Label>
          <Label>{__("recipientEmail", "E-mail address")}</Label>
          <Label>{__("recipientKey", "Key")}</Label>
          <span className="w-9" />
        </div>

        {rows.map((row, index) => (
          <div key={index} className="grid grid-cols-1 gap-2 md:grid-cols-[1fr_1.4fr_1fr_auto]">
            <Input
              aria-label={__("recipientLabel", "Name")}
              value={row.label}
              onChange={(e) => update(index, { label: e.target.value })}
              placeholder={__("recipientLabelPlaceholder", "Sales Munich")}
            />
            <Input
              aria-label={__("recipientEmail", "E-mail address")}
              type="email"
              value={row.email}
              onChange={(e) => update(index, { email: e.target.value })}
              placeholder="vertrieb@example.com"
            />
            <Input
              aria-label={__("recipientKey", "Key")}
              value={row.ref}
              onChange={(e) => update(index, { ref: e.target.value })}
              placeholder={__("recipientKeyPlaceholder", "generated from the name")}
              className="font-mono text-xs"
            />
            <Button
              type="button"
              variant="ghost"
              size="icon"
              aria-label={__("remove", "Remove")}
              onClick={() => setRows((current) => current.filter((_, i) => i !== index))}
            >
              <Trash2 className="h-4 w-4" />
            </Button>
          </div>
        ))}

        {!loading && rows.length === 0 && (
          <p className="text-sm text-muted-foreground">{__("recipientsEmpty", "No recipients yet.")}</p>
        )}

        <div className="flex gap-2">
          <Button type="button" variant="outline" onClick={() => setRows((current) => [...current, emptyRow()])} disabled={loading}>
            <Plus className="mr-2 h-4 w-4" />
            {__("recipientAdd", "Add recipient")}
          </Button>
          <Button type="button" onClick={save} disabled={loading || saving}>
            {__("save", "Save")}
          </Button>
        </div>
        <p className="text-[0.8rem] text-muted-foreground">
          {__(
            "recipientKeyHelp",
            "Changing a key disconnects the forms that use it. Letters, digits and _ . : - only."
          )}
        </p>
      </div>

      {fromFilter.length > 0 && (
        <div className="space-y-2">
          <h4 className="text-sm font-medium">{__("recipientsFromFilter", "Added by the theme or a plugin")}</h4>
          <ul className="space-y-1 text-sm text-muted-foreground">
            {fromFilter.map((row) => (
              <li key={row.ref}>
                <span className="font-mono text-xs">{row.ref}</span> – {row.label} &lt;{row.email}&gt;
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  )
}
