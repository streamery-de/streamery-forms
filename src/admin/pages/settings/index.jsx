import { Separator } from "@/components/ui/separator"
import { GeneralForm } from "@/admin/pages/settings/general-form"
import SettingsLayout from "@/admin/pages/settings/layout"
import { useOutlet } from "react-router-dom"

export default function Settings() {
  // The page of a nested route (mailboxes, SMTP, add-ons, ...), null on /settings itself.
  const page = useOutlet()

  return (
    <SettingsLayout>
      {page || (
        <div className="space-y-6">
          <div>
            <h3 className="text-lg font-medium">General Settings</h3>
            <p className="text-sm text-muted-foreground">
              Manage your general plugin settings and preferences.
            </p>
          </div>
          <Separator />
          <GeneralForm />
        </div>
      )}
    </SettingsLayout>
  )
}