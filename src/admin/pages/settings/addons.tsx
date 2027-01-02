"use client"

import { CheckCircle2, ExternalLink } from "lucide-react"

import { __ } from "@/lib/i18n"
import { getAddons } from "@/lib/addons"
import { Button } from "@/components/ui/button"
import { Separator } from "@/components/ui/separator"

export default function AddonsPage() {
  const addons = getAddons()

  return (
    <div className="space-y-6">
      <div>
        <h3 className="text-lg font-medium">{__("addonsTitle", "Add-ons")}</h3>
        <p className="text-sm text-muted-foreground">
          {__("addonsDescription", "Separate plugins that build on Streamery Forms. Install only what you need.")}
        </p>
      </div>
      <Separator />

      {addons.length === 0 && (
        <p className="text-sm text-muted-foreground">{__("addonsEmpty", "There are no add-ons to show.")}</p>
      )}

      {addons.length > 0 && (
        <ul className="divide-y rounded-lg border">
          {addons.map((addon) => (
            <li key={addon.slug} className="flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between">
              <div className="min-w-0 space-y-1 text-sm">
                <p className="flex flex-wrap items-center gap-x-2 font-medium">
                  {addon.name}
                  {addon.state === "active" && (
                    <span className="inline-flex items-center gap-1 text-xs font-normal text-green-700 dark:text-green-500">
                      <CheckCircle2 className="h-3.5 w-3.5" aria-hidden="true" />
                      {__("addonsActive", "Active")}
                    </span>
                  )}
                  {addon.state === "inactive" && (
                    <span className="text-xs font-normal text-muted-foreground">
                      {__("addonsInactive", "Installed, not active")}
                    </span>
                  )}
                  {addon.version && <span className="text-xs font-normal text-muted-foreground">{addon.version}</span>}
                </p>
                <p className="text-muted-foreground">{addon.description}</p>
              </div>
              <div className="flex shrink-0 gap-2">
                {addon.open && (
                  <Button asChild size="sm">
                    <a href={addon.open}>
                      {__("addonsOpen", "Open")}
                      <span className="sr-only"> {addon.name}</span>
                    </a>
                  </Button>
                )}
                {addon.url && (
                  <Button asChild size="sm" variant="outline">
                    <a href={addon.url} target="_blank" rel="noopener noreferrer">
                      {__("addonsMore", "Learn more")}
                      <span className="sr-only">
                        {" "}
                        {addon.name} {__("addonsNewTab", "(opens in a new tab)")}
                      </span>
                      <ExternalLink className="ml-2 h-3.5 w-3.5" aria-hidden="true" />
                    </a>
                  </Button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
