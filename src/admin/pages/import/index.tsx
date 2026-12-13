import React, { useEffect, useMemo, useState } from "react";
import { apiGet, apiPost } from "@/lib/api";
import { __ } from "@/lib/i18n";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { ChevronDown, ChevronRight, ExternalLink, FileUp, Database } from "lucide-react";
import { serializeTree, type BlockNode } from "./blocks";

type ImportState = {
  pattern_id: number;
  title: string;
  edit_link: string;
  modified: boolean;
} | null;

type Summary = {
  id: number;
  title: string;
  is_active: boolean;
  field_count: number;
  entry_count: number | null;
  imported: ImportState;
};

type ReportLine = { level: "ok" | "approx" | "skipped"; subject: string; message: string };

type Plan = {
  source_id: number;
  title: string;
  form_identifier: string;
  blocks: BlockNode[];
  feeds: unknown[];
  report: ReportLine[];
  counts: { ok: number; approx: number; skipped: number };
  summary: Summary;
};

type SaveResult = {
  status: "created" | "updated" | "skipped_modified";
  pattern_id: number;
  edit_link: string;
  title: string;
  feeds?: number;
};

type Outcome = { result?: SaveResult; error?: string };

type EmbedPost = {
  post_id: number;
  title: string;
  post_type: string;
  edit_link: string;
  forms: number[];
  replaceable: number;
  kept: number;
};

const unwrap = <T,>(res: any): T => (res && typeof res === "object" && "data" in res ? res.data : res) as T;

export default function ImportPage() {
  const [status, setStatus] = useState<{ has_tables: boolean; gravity_active: boolean; forms: Summary[] } | null>(null);
  const [source, setSource] = useState<"database" | "file">("database");
  const [fileText, setFileText] = useState<string>("");
  const [fileName, setFileName] = useState<string>("");
  const [plans, setPlans] = useState<Plan[] | null>(null);
  const [selected, setSelected] = useState<Record<number, boolean>>({});
  const [open, setOpen] = useState<Record<number, boolean>>({});
  const [force, setForce] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [outcomes, setOutcomes] = useState<Record<number, Outcome>>({});
  const [embeds, setEmbeds] = useState<EmbedPost[] | null>(null);
  const [embedResult, setEmbedResult] = useState<string | null>(null);

  useEffect(() => {
    apiGet("/import/gravityforms/status")
      .then((res) => {
        const data = unwrap<{ has_tables: boolean; gravity_active: boolean; forms: Summary[] }>(res);
        setStatus(data);
        if (!data.has_tables || data.forms.length === 0) setSource("file");
      })
      .catch((e) => setError(e?.message ?? __("errorOccurred")));
  }, []);

  const analyze = async () => {
    setBusy("analyze");
    setError(null);
    setOutcomes({});
    try {
      const res = await apiPost("/import/gravityforms/convert", source === "file" ? { source, file: fileText } : { source });
      const list = unwrap<{ forms: Plan[] }>(res).forms;
      setPlans(list);
      const sel: Record<number, boolean> = {};
      list.forEach((p) => (sel[p.source_id] = !p.summary.imported?.modified));
      setSelected(sel);
    } catch (e: any) {
      setError(e?.message ?? __("errorOccurred"));
    } finally {
      setBusy(null);
    }
  };

  const onFile = (file?: File) => {
    if (!file) return;
    setFileName(file.name);
    const reader = new FileReader();
    reader.onload = () => setFileText(String(reader.result ?? ""));
    reader.readAsText(file);
  };

  const chosen = useMemo(() => (plans ?? []).filter((p) => selected[p.source_id]), [plans, selected]);

  const runImport = async () => {
    setBusy("import");
    setError(null);
    const next: Record<number, Outcome> = {};
    for (const plan of chosen) {
      try {
        const { content, invalid } = serializeTree(plan.blocks);
        if (invalid.length) {
          next[plan.source_id] = {
            error: __("gfImportInvalidBlocks", "Invalid blocks after conversion:") + " " + invalid.join(", "),
          };
          setOutcomes({ ...next });
          continue;
        }
        const res = await apiPost("/import/gravityforms/save", {
          plan: { source_id: plan.source_id, title: plan.title, form_identifier: plan.form_identifier, feeds: plan.feeds },
          content,
          force,
        });
        next[plan.source_id] = { result: unwrap<SaveResult>(res) };
      } catch (e: any) {
        next[plan.source_id] = { error: e?.message ?? __("errorOccurred") };
      }
      setOutcomes({ ...next });
    }
    setBusy(null);
  };

  const findEmbeds = async () => {
    setBusy("embeds");
    setEmbedResult(null);
    try {
      const res = await apiGet("/import/gravityforms/embeds");
      setEmbeds(unwrap<{ posts: EmbedPost[] }>(res).posts);
    } catch (e: any) {
      setError(e?.message ?? __("errorOccurred"));
    } finally {
      setBusy(null);
    }
  };

  const replaceEmbeds = async () => {
    if (!window.confirm(__("gfImportReplaceConfirm", "Replace the embedded Gravity forms on these pages? A revision of every page is saved first."))) return;
    setBusy("replace");
    try {
      const res = await apiPost("/import/gravityforms/embeds/replace", { dry_run: false });
      const data = unwrap<{ posts: number; replaced: number; kept: number; missing: number[] }>(res);
      setEmbedResult(
        __("gfImportReplaced", "Replaced: %1$d in %2$d pages. Kept as shortcode: %3$d.")
          .replace("%1$d", String(data.replaced))
          .replace("%2$d", String(data.posts))
          .replace("%3$d", String(data.kept)) +
          (data.missing.length ? " " + __("gfImportNotImported", "Not imported yet:") + " #" + data.missing.join(", #") : "")
      );
      await findEmbeds();
    } catch (e: any) {
      setError(e?.message ?? __("errorOccurred"));
    } finally {
      setBusy(null);
    }
  };

  const levelBadge = (level: ReportLine["level"]) => {
    const map = {
      ok: { label: __("gfImportOk", "taken over"), cls: "bg-emerald-100 text-emerald-800" },
      approx: { label: __("gfImportApprox", "approximated"), cls: "bg-amber-100 text-amber-800" },
      skipped: { label: __("gfImportSkipped", "left out"), cls: "bg-rose-100 text-rose-800" },
    } as const;
    const m = map[level];
    return <span className={`inline-block rounded px-1.5 py-0.5 text-[11px] font-medium ${m.cls}`}>{m.label}</span>;
  };

  if (!status && !error) {
    return <div className="p-6 text-muted-foreground">{__("loading")}</div>;
  }

  return (
    <div className="p-6 space-y-8 max-w-5xl">
      <div>
        <h2 className="text-lg font-semibold">{__("gfImportTitle", "Import from Gravity Forms")}</h2>
        <p className="text-sm text-muted-foreground mt-1">
          {__(
            "gfImportIntro",
            "Each Gravity form becomes a synced pattern with a Streamery form, its notifications become e-mail feeds. Nothing is saved before you click Import. Entries stay in Gravity Forms."
          )}
        </p>
      </div>

      {error ? <p className="text-destructive text-sm">{error}</p> : null}

      <section className="rounded-md border p-4 space-y-4">
        <h3 className="font-medium">{__("gfImportSource", "1. Source")}</h3>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className={`flex gap-3 rounded-md border p-3 cursor-pointer ${source === "database" ? "border-primary bg-muted/50" : ""} ${!status?.has_tables ? "opacity-50 cursor-not-allowed" : ""}`}>
            <input type="radio" name="gf-source" checked={source === "database"} disabled={!status?.has_tables} onChange={() => setSource("database")} />
            <span>
              <span className="flex items-center gap-2 font-medium"><Database className="h-4 w-4" />{__("gfImportFromSite", "Gravity Forms on this site")}</span>
              <span className="block text-xs text-muted-foreground mt-1">
                {status?.has_tables
                  ? __("gfImportFormsFound", "%d forms found").replace("%d", String(status.forms.length)) +
                    (status.gravity_active ? "" : " · " + __("gfImportGfInactive", "Gravity Forms is not active (that is fine)"))
                  : __("gfImportNoTables", "No Gravity Forms data on this site")}
              </span>
            </span>
          </label>
          <label className={`flex gap-3 rounded-md border p-3 cursor-pointer ${source === "file" ? "border-primary bg-muted/50" : ""}`}>
            <input type="radio" name="gf-source" checked={source === "file"} onChange={() => setSource("file")} />
            <span className="min-w-0">
              <span className="flex items-center gap-2 font-medium"><FileUp className="h-4 w-4" />{__("gfImportFromFile", "Export file (JSON)")}</span>
              <span className="block text-xs text-muted-foreground mt-1">{__("gfImportFileHint", "Gravity Forms → Import/Export → Export Forms on the old site.")}</span>
              {source === "file" ? (
                <input className="mt-2 block text-xs" type="file" accept=".json,application/json" onChange={(e) => onFile(e.target.files?.[0])} />
              ) : null}
              {fileName ? <span className="block text-xs mt-1">{fileName}</span> : null}
            </span>
          </label>
        </div>
        <Button onClick={analyze} disabled={busy !== null || (source === "file" && !fileText)}>
          {busy === "analyze" ? __("loading") : __("gfImportAnalyze", "Analyze forms")}
        </Button>
      </section>

      {plans ? (
        <section className="rounded-md border p-4 space-y-4">
          <h3 className="font-medium">{__("gfImportReview", "2. Review and import")}</h3>
          {plans.length === 0 ? <p className="text-sm text-muted-foreground">{__("gfImportNone", "No forms found.")}</p> : null}
          <ul className="divide-y rounded-md border">
            {plans.map((plan) => {
              const outcome = outcomes[plan.source_id];
              const imported = plan.summary.imported;
              return (
                <li key={plan.source_id} className="p-3">
                  <div className="flex flex-wrap items-center gap-3">
                    <input
                      type="checkbox"
                      aria-label={plan.title}
                      checked={!!selected[plan.source_id]}
                      onChange={(e) => setSelected({ ...selected, [plan.source_id]: e.target.checked })}
                    />
                    <button
                      type="button"
                      className="flex items-center gap-1 font-medium text-left"
                      aria-expanded={!!open[plan.source_id]}
                      onClick={() => setOpen({ ...open, [plan.source_id]: !open[plan.source_id] })}
                    >
                      {open[plan.source_id] ? <ChevronDown className="h-4 w-4" /> : <ChevronRight className="h-4 w-4" />}
                      {plan.title}
                    </button>
                    <span className="text-xs text-muted-foreground font-mono">#{plan.source_id} → {plan.form_identifier}</span>
                    <span className="text-xs text-muted-foreground">
                      {__("gfImportFields", "%d fields").replace("%d", String(plan.summary.field_count))} · {__("gfImportFeeds", "%d e-mail feeds").replace("%d", String(plan.feeds.length))}
                    </span>
                    <span className="ml-auto flex gap-1">
                      {plan.counts.approx ? <Badge variant="outline" className="border-amber-300 text-amber-800">{plan.counts.approx} {__("gfImportApprox", "approximated")}</Badge> : null}
                      {plan.counts.skipped ? <Badge variant="outline" className="border-rose-300 text-rose-800">{plan.counts.skipped} {__("gfImportSkipped", "left out")}</Badge> : null}
                      {imported ? (
                        <Badge variant="secondary">{imported.modified ? __("gfImportEdited", "imported, edited since") : __("gfImportAlready", "already imported")}</Badge>
                      ) : null}
                    </span>
                  </div>

                  {outcome ? (
                    <p className={`mt-2 text-sm ${outcome.error ? "text-destructive" : ""}`}>
                      {outcome.error
                        ? outcome.error
                        : outcome.result?.status === "skipped_modified"
                          ? __("gfImportSkippedModified", "Skipped: the pattern was edited after the last import.")
                          : outcome.result?.status === "updated"
                            ? __("gfImportUpdated", "Updated.")
                            : __("gfImportCreated", "Imported.")}
                      {outcome.result?.edit_link ? (
                        <a className="ml-2 inline-flex items-center gap-1 text-primary hover:underline" href={outcome.result.edit_link} target="_blank" rel="noopener noreferrer">
                          {__("gfImportEditPattern", "Edit pattern")} <ExternalLink className="h-3 w-3" />
                        </a>
                      ) : null}
                    </p>
                  ) : null}

                  {open[plan.source_id] ? (
                    <table className="mt-3 w-full text-sm">
                      <tbody>
                        {plan.report.map((line, i) => (
                          <tr key={i} className="border-t align-top">
                            <td className="py-1.5 pr-3 w-28">{levelBadge(line.level)}</td>
                            <td className="py-1.5 pr-3 w-48 font-medium">{line.subject}</td>
                            <td className="py-1.5 text-muted-foreground">{line.message}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  ) : null}
                </li>
              );
            })}
          </ul>
          <div className="flex flex-wrap items-center gap-4">
            <Button onClick={runImport} disabled={busy !== null || chosen.length === 0}>
              {busy === "import" ? __("loading") : __("gfImportRun", "Import selected (%d)").replace("%d", String(chosen.length))}
            </Button>
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={force} onChange={(e) => setForce(e.target.checked)} />
              {__("gfImportForce", "Also overwrite patterns edited after the import")}
            </label>
          </div>
        </section>
      ) : null}

      <section className="rounded-md border p-4 space-y-3">
        <h3 className="font-medium">{__("gfImportEmbeds", "3. Embedded forms")}</h3>
        <p className="text-sm text-muted-foreground">
          {__(
            "gfImportEmbedsIntro",
            "While Gravity Forms is inactive, its shortcode and block show the imported form. You can also replace them in the content with the pattern."
          )}
        </p>
        <div className="flex gap-2">
          <Button variant="outline" onClick={findEmbeds} disabled={busy !== null}>
            {busy === "embeds" ? __("loading") : __("gfImportFindEmbeds", "Find embedded forms")}
          </Button>
          {embeds && embeds.some((p) => p.replaceable > 0) ? (
            <Button onClick={replaceEmbeds} disabled={busy !== null}>
              {__("gfImportReplace", "Replace with patterns")}
            </Button>
          ) : null}
        </div>
        {embedResult ? <p className="text-sm">{embedResult}</p> : null}
        {embeds ? (
          embeds.length === 0 ? (
            <p className="text-sm text-muted-foreground">{__("gfImportNoEmbeds", "No page embeds a Gravity form.")}</p>
          ) : (
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-muted-foreground">
                  <th className="py-1 pr-3 font-medium">{__("postTitle")}</th>
                  <th className="py-1 pr-3 font-medium">{__("gfImportForms", "Gravity forms")}</th>
                  <th className="py-1 pr-3 font-medium">{__("gfImportReplaceable", "replaceable")}</th>
                  <th className="py-1 font-medium">{__("gfImportKept", "stays shortcode")}</th>
                </tr>
              </thead>
              <tbody>
                {embeds.map((p) => (
                  <tr key={p.post_id} className="border-t">
                    <td className="py-1.5 pr-3">
                      <a className="text-primary hover:underline" href={p.edit_link} target="_blank" rel="noopener noreferrer">{p.title}</a>
                      <span className="ml-2 text-xs text-muted-foreground">{p.post_type}</span>
                    </td>
                    <td className="py-1.5 pr-3 font-mono text-xs">#{p.forms.join(", #")}</td>
                    <td className="py-1.5 pr-3">{p.replaceable}</td>
                    <td className="py-1.5">{p.kept}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )
        ) : null}
      </section>
    </div>
  );
}
