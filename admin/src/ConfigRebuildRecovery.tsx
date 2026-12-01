import { Alert, Button, Checkbox, Group, Modal, Stack, Text } from "@mantine/core";
import { __ } from "@wordpress/i18n";
import { useEffect, useRef, useState } from "react";
const D = "smartcloud-static-publisher";
type Preview = { required: boolean; canRestart: boolean; reason: string; profile: { id: string; bindingRevision: string | number } | null; confirmationToken?: string };
type Props = { request: <T>(path: string, init?: RequestInit) => Promise<T>; onHelp?: () => void; onQueued?: () => void; onRequiredChange?: (required: boolean) => void; active?: boolean };
export default function ConfigRebuildRecovery({ request, onHelp, onQueued, onRequiredChange, active = true }: Props) {
 const requestRef = useRef(request);
 const requiredChangeRef = useRef(onRequiredChange);
 useEffect(() => { requestRef.current = request; requiredChangeRef.current = onRequiredChange; }, [request, onRequiredChange]);
 const pending = useRef(false);
 const [preview, setPreview] = useState<Preview | null>(null);
 const [error, setError] = useState(""); const [opened, setOpened] = useState(false);
 const [confirmed, setConfirmed] = useState(false); const [loading, setLoading] = useState(false); const [checking, setChecking] = useState(false);
 const refresh = async () => { setChecking(true); try { const next = await requestRef.current<Preview>("/configuration-rebuild", { cache: "no-store" }); setPreview(next); requiredChangeRef.current?.(next.required); setError(""); } catch (e) { setError(e instanceof Error ? e.message : __("Could not check recovery status.", D)); } finally { setChecking(false); } };
 useEffect(() => { let cancelled = false; if (active) queueMicrotask(() => { if (!cancelled) void refresh(); }); return () => { cancelled = true; }; }, [active]);
 const submit = async () => {
  if (pending.current || checking || !confirmed || !preview?.required || !preview.canRestart || !preview.confirmationToken) return;
  pending.current = true; setLoading(true);
  try { await requestRef.current("/configuration-rebuild", { method: "POST", body: JSON.stringify({ confirmed: true, confirmationToken: preview.confirmationToken }) }); setOpened(false); setConfirmed(false); await refresh(); onQueued?.(); }
  catch (e) { const message = e instanceof Error ? e.message : __("Could not restart the full publish.", D); setConfirmed(false); await refresh(); setError(message); }
  finally { pending.current = false; setLoading(false); }
 };
 if (!active || (!preview?.required && !error)) return null;
 return <><Alert color="yellow" title={preview?.required ? __("Configuration rebuild requires a full publish", D) : __("Configuration rebuild status unavailable", D)} role="alert" style={{ overflowWrap: "anywhere" }}><Stack gap="xs">
  {error && <Text size="sm">{__("Recovery status: ", D)}{error}</Text>}
  {preview?.required && <><Text size="sm">{preview.profile ? `${__("Backend profile", D)}: ${preview.profile.id} (${__("binding revision", D)} ${preview.profile.bindingRevision})` : __("Backend profile is unavailable.", D)}</Text>
  {preview.reason && <Text size="sm">{preview.reason}</Text>}<Group gap="xs"><Button size="xs" disabled={!preview.canRestart || !preview.confirmationToken} onClick={() => { setConfirmed(false); setOpened(true); void refresh(); }}>{__("Restart full publish", D)}</Button></Group></>}
  <Group gap="xs"><Button size="xs" variant="light" loading={checking} onClick={() => void refresh()}>{__("Refresh status", D)}</Button>{onHelp && <Button size="xs" variant="subtle" onClick={onHelp}>{__("Help", D)}</Button>}</Group>
 </Stack></Alert><Modal opened={opened} onClose={() => { if (!loading) setOpened(false); }} title={__("Restart full publish", D)} centered zIndex={100002} closeOnClickOutside={!loading} closeOnEscape={!loading} withCloseButton={!loading}><Stack>
  <Text size="sm">{__("The old partial rebuild will be abandoned and its backup retained. A new full crawl and publish will use the latest saved settings. Deployment remains blocked until it completes successfully. Unsaved settings will not be saved.", D)}</Text>
  {preview?.profile && <Text size="sm">{__("Backend profile", D)}: {preview.profile.id} ({__("binding revision", D)} {preview.profile.bindingRevision})</Text>}{preview?.reason && <Text size="sm">{preview.reason}</Text>}{error && <Alert color="red" role="alert">{error}</Alert>}
  <Checkbox checked={confirmed} onChange={event => setConfirmed(event.currentTarget.checked)} disabled={loading} label={__("I understand and want to restart the full publish.", D)} />
  <Group justify="flex-end"><Button variant="default" disabled={loading} onClick={() => setOpened(false)}>{__("Cancel", D)}</Button><Button loading={loading} disabled={checking || !confirmed || !preview?.required || !preview.canRestart || !preview.confirmationToken} onClick={() => void submit()}>{__("Confirm restart", D)}</Button></Group>
 </Stack></Modal></>;
}
