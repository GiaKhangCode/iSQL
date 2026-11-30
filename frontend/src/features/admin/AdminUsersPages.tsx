import { Select } from "@/shared/ui/Select";
import { useListOrder } from "@/shared/components/ListSortSelect";
import { useListDateFilters } from "@/shared/components/ListDateFilters";
import { Table, TableRow } from "@/shared/ui/Table";
import { TranslatedText } from "@/shared/ui/TranslatedText";
import { useLanguage } from "@/shared/context/LanguageContext";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { Link, useLocation, useNavigate, useParams } from "react-router-dom";
import { Dialog, ErrorState, Status, Loading } from "@/shared/ui/ui";
import { adminService, userRoleNames, type AdminUser, type RoleOption, type UserPage } from "@/features/admin/adminService";
import { useDebounced } from "@/shared/hooks/useDebounced";
import { ApiError } from "@/shared/api/apiClient";
import { ListFilter, Upload, Download } from "lucide-react";
import { TeacherListFilters } from "@/shared/components/TeacherListFilters";
import { TeacherListPagination } from "@/shared/components/TeacherListPagination";
import { TeacherListLoading } from "@/shared/components/TeacherListLoading";

import { PageIntro, Field, Notice, AddUserDialog, BulkImportDialog } from "@/features/admin/AdminShared";
import { notify } from "@/shared/ui/notify";

export function AdminUsersPage() {
  const { t: tr } = useLanguage("admin");
  const location = useLocation();
  const navigate = useNavigate();
  const [selectedEmail, setSelectedEmail] = useState("");
  const order = useListOrder();
  const dates = useListDateFilters();
  const [query, setQuery] = useState("");
  const [roleFilter, setRoleFilter] = useState("All roles");
  const [roleOptions, setRoleOptions] = useState<RoleOption[]>([]);
  const [statusFilter, setStatusFilter] = useState("All statuses");
  const [actionsTarget, setActionsTarget] = useState<HTMLDivElement | null>(null);
  const tableScrollRef = useRef<HTMLDivElement>(null);
  const pageSize = 15;
  const [dialog, setDialog] = useState(false);
  const [bulkImportDialog, setBulkImportDialog] = useState(false);
  const [response, setResponse] = useState<UserPage | null>(null);
  const [pendingRole, setPendingRole] = useState<string | null>(null);
  const [loadError, setLoadError] = useState("");
  const [reloadKey, setReloadKey] = useState(0);
  const search = useDebounced(query.trim());
  // The page belongs to one set of filters: changing a filter starts again at page 1.
  const filterKey = JSON.stringify([search, roleFilter, statusFilter, dates.key, order.value]);
  const [pageState, setPageState] = useState({ key: filterKey, page: 1 });
  const page = pageState.key === filterKey ? pageState.page : 1;
  const setPage = (next: number) => setPageState({ key: filterKey, page: next });
  /** Account to jump to on the next load (coming back from editing, or just created). */
  const focusEmail = useRef((location.state as { selectedEmail?: string } | null)?.selectedEmail || "");

  useEffect(() => {
    adminService.getRoleOptions().then(setRoleOptions).catch(() => setRoleOptions([]));
    if (location.state) window.history.replaceState({}, document.title);
  }, []);

  useEffect(() => {
    let active = true;
    const focus = focusEmail.current;
    adminService.getUsers({
      page, perPage: pageSize, search,
      role: roleFilter === "All roles" ? "" : roleFilter,
      status: statusFilter === "All statuses" ? "" : statusFilter,
      dateFrom: dates.created.from, dateTo: dates.created.to,
      order: order.value === "ascending" ? "asc" : "desc",
      focus: focus || undefined,
    }).then(result => {
      if (!active) return;
      setLoadError("");
      setResponse(result);
      if (focus) {
        focusEmail.current = "";
        setPage(result.page);
        setSelectedEmail(focus);
      }
    }).catch(err => {
      if (active) setLoadError(err instanceof Error ? err.message : "Failed to load users.");
    });
    return () => { active = false; };
  }, [filterKey, page, reloadKey]);

  const pageUsers = response?.data ?? [];
  const total = response?.total ?? 0;
  const currentPage = response?.page ?? page;
  const pageCount = Math.max(1, Math.ceil(total / pageSize));
  const firstIndex = (currentPage - 1) * pageSize;
  const selected = pageUsers.find((user) => user.email === selectedEmail) || pageUsers[0];
  const filtering = Boolean(search || dates.created.from || dates.created.to) || roleFilter !== "All roles" || statusFilter !== "All statuses";

  useEffect(() => {
    setPendingRole(null);
  }, [selected?.email]);

  useEffect(() => {
    tableScrollRef.current?.scrollTo({ top: 0 });
  }, [currentPage, filterKey]);

  async function handleUpdateAccountType(userToUpdate: AdminUser, newType: AdminUser["account_type"]) {
    try {
      const updated = await adminService.updateUser(userToUpdate.email, { account_type: newType });
      setResponse(current => current && { ...current, data: current.data.map(u => u.email === updated.email ? updated : u) });
      notify.success(tr("Account type updated"), updated.name);
    } catch (err: any) {
      notify.fail(tr("Failed to update account type"), err, tr);
    }
  }

  async function exportCsv() {
    try {
      const csv = await adminService.exportUsers();
      const url = URL.createObjectURL(new Blob([csv], { type: "text/csv" }));
      const link = document.createElement("a");
      link.href = url;
      link.download = "uit-sql-users.csv";
      link.click();
      URL.revokeObjectURL(url);
    } catch (err) {
      notify.fail(tr("Could not export users"), err, tr);
    }
  }

  const chooseUser = (user: AdminUser) => {
    if (selected?.email === user.email) {
      navigate(`/admin/users/${encodeURIComponent(user.email)}/edit`);
    } else {
      setSelectedEmail(user.email);
    }
  };

  if (!response && !loadError) {
    return (
      <section className="teacher-page teacher-list-page compact-teacher-exam-sessions admin-users-page">
        <h1 className="sr-only"><TranslatedText>{tr("Users")}</TranslatedText></h1>
        <TeacherListLoading
          label={tr("Loading users…")}
          createLabel={tr("Add user")}
          onCreate={() => setDialog(true)}
          columns={5}
        />
      </section>
    );
  }

  if (loadError) {
    return (
      <section className="teacher-page teacher-list-page compact-teacher-exam-sessions admin-users-page">
        <h1 className="sr-only"><TranslatedText>{tr("Users")}</TranslatedText></h1>
        <ErrorState
          title={tr("Could not load users")}
          message={tr(loadError)}
          onRetry={() => { setLoadError(""); setReloadKey(key => key + 1); }}
        />
      </section>
    );
  }

  return (
    <section className="teacher-page teacher-list-page compact-teacher-exam-sessions admin-users-page">
      <h1 className="sr-only"><TranslatedText>{tr("Users")}</TranslatedText></h1>
      <div className="teacher-list-detail-layout teacher-filter-layout">
        <div className="teacher-list-detail-main">
          <TeacherListFilters
            order={order}
            dates={dates}
            suggestions={pageUsers.map((user, index) => ({
              id: user.id || String(index),
              title: user.name,
              value: user.email,
              description: `${user.email} · ${userRoleNames(user)}`,
            }))}
            search={query}
            onSearchChange={setQuery}
            searchLabel={tr("Search name or email...")}
            actionsTarget={actionsTarget}
            createLabel={tr("Add user")}
            onCreate={() => setDialog(true)}
            secondaryAction={
              <div className="admin-user-secondary-actions">
                <button
                  type="button"
                  className="button admin-action-btn"
                  onClick={() => setBulkImportDialog(true)}
                >
                  <Upload size={14} aria-hidden="true" />
                  <TranslatedText>{tr("Import Users")}</TranslatedText>
                </button>
                <button
                  type="button"
                  className="button admin-action-btn"
                  onClick={exportCsv}
                  disabled={!response}
                >
                  <Download size={14} aria-hidden="true" />
                  <TranslatedText>{tr("Export CSV")}</TranslatedText>
                </button>
              </div>
            }
            filters={[
              {
                key: "role",
                label: tr("ROLE"),
                value: roleFilter,
                defaultValue: "All roles",
                onChange: setRoleFilter,
                icon: <ListFilter size={17} aria-hidden="true" />,
                options: [
                  { value: "All roles", label: tr("All roles") },
                  ...roleOptions.map((option) => ({ value: option.id, label: option.name })),
                ],
              },
              {
                key: "status",
                label: tr("STATUS"),
                value: statusFilter,
                defaultValue: "All statuses",
                onChange: setStatusFilter,
                icon: <ListFilter size={17} aria-hidden="true" />,
                options: [
                  { value: "All statuses", label: tr("All statuses") },
                  { value: "Active", label: tr("Active") },
                  { value: "Inactive", label: tr("Inactive") },
                ],
              },
            ]}
            onReset={() => {
              setQuery("");
              setRoleFilter("All roles");
              setStatusFilter("All statuses");
            }}
          />
          <div ref={tableScrollRef} className="teacher-table-scroll teacher-list-table-scroll sticky-list-table-wrap">
            <Table className="teacher-table teacher-user-list-table sticky-list-table">
              <thead>
                <tr>
                  <th><TranslatedText>{tr("ID")}</TranslatedText></th>
                  <th><TranslatedText>{tr("NAME / EMAIL")}</TranslatedText></th>
                  <th><TranslatedText>{tr("ROLE")}</TranslatedText></th>
                  <th><TranslatedText>{tr("STATUS")}</TranslatedText></th>
                  <th><TranslatedText>{tr("LAST ACTIVE")}</TranslatedText></th>
                </tr>
              </thead>
              <tbody>
                {pageUsers.map((user, index) => (
                  <TableRow
                    selected={selected?.email === user.email}
                    key={user.email}
                    className={`teacher-selectable-list-row${selected?.email === user.email ? " is-selected" : ""}`}
                    onClick={() => chooseUser(user)}
                    onDoubleClick={() => navigate(`/admin/users/${encodeURIComponent(user.email)}/edit`)}
                  >
                    <td data-label="ID">{firstIndex + index + 1}</td>
                    <td data-label={tr("NAME / EMAIL")}>
                      <button
                        type="button"
                        className="teacher-selectable-row-title"
                        onClick={(event) => {
                          event.stopPropagation();
                          chooseUser(user);
                        }}
                      >
                        {user.name}
                      </button>
                      <small className="teacher-row-subtext">{user.email}</small>
                    </td>
                    <td data-label={tr("ROLE")}>{userRoleNames(user)}</td>
                    <td data-label={tr("STATUS")}><Status value={user.status} /></td>
                    <td data-label={tr("LAST ACTIVE")}>{user.lastActive || "—"}</td>
                  </TableRow>
                ))}
                {!pageUsers.length && (
                  <tr>
                    <td className="teacher-empty-row" colSpan={5}>
                      <TranslatedText>{filtering ? tr("No matching accounts") : tr("No accounts yet")}</TranslatedText>
                    </td>
                  </tr>
                )}
              </tbody>
            </Table>
          </div>
          <TeacherListPagination
            summary={
              <>
                <TranslatedText>{tr("Showing")}</TranslatedText>{" "}
                {total ? firstIndex + 1 : 0}–{firstIndex + pageUsers.length}{" "}
                <TranslatedText>{tr("of")}</TranslatedText> {total}{" "}
                <TranslatedText>{tr("accounts")}</TranslatedText>
              </>
            }
            paginationLabel={tr("User pages")}
            pageIndicator={
              <>
                <TranslatedText>{tr("Page")}</TranslatedText> {currentPage}{" "}
                <TranslatedText>{tr("of")}</TranslatedText> {pageCount}
              </>
            }
            previousLabel={<TranslatedText>{tr("← Previous")}</TranslatedText>}
            nextLabel={<TranslatedText>{tr("Next →")}</TranslatedText>}
            page={currentPage}
            pageCount={pageCount}
            onPageChange={(nextPage) => {
              setPage(nextPage);
              setSelectedEmail("");
            }}
          />
        </div>
        <div className="teacher-filter-side">
          <div ref={setActionsTarget} className="teacher-filter-actions" />
          <aside className="teacher-list-detail-panel">
            {selected ? (
              <>
                <span className="teacher-detail-eyebrow">
                  <TranslatedText>{tr("ACCOUNT DETAILS")}</TranslatedText>
                </span>
                <h2>{selected.name}</h2>
                <p className="muted">{selected.email}</p>
                <dl className="teacher-list-detail-facts">
                  <div>
                    <dt><TranslatedText>{tr("Roles")}</TranslatedText></dt>
                    <dd>
                      {userRoleNames(selected)}
                      {" · "}
                      <Link to="/admin/roles"><TranslatedText>{tr("Manage roles")}</TranslatedText></Link>
                    </dd>
                  </div>
                  <div>
                    <dt><TranslatedText>{tr("Account type")}</TranslatedText></dt>
                    <dd>
                      <Select
                        value={pendingRole ?? selected.account_type}
                        onChange={(e) => setPendingRole(e.target.value)}
                        className="admin-user-role-select"
                      >
                        <option value="student">{tr("Student")}</option>
                        <option value="staff">{tr("Staff")}</option>
                      </Select>
                    </dd>
                  </div>
                  {pendingRole && pendingRole !== selected.account_type && (
                    <div className="admin-user-save-role-row">
                      <button
                        type="button"
                        className="button primary"
                        onClick={() => {
                          handleUpdateAccountType(selected, pendingRole as AdminUser["account_type"]);
                          setPendingRole(null);
                        }}
                      >
                        <TranslatedText>{tr("Save account type")}</TranslatedText>
                      </button>
                    </div>
                  )}
                  <div>
                    <dt><TranslatedText>{tr("Status")}</TranslatedText></dt>
                    <dd><Status value={selected.status} /></dd>
                  </div>
                  <div>
                    <dt><TranslatedText>{tr("Joined")}</TranslatedText></dt>
                    <dd>{selected.joined || "—"}</dd>
                  </div>
                  <div>
                    <dt><TranslatedText>{tr("Last active")}</TranslatedText></dt>
                    <dd>{selected.lastActive || "—"}</dd>
                  </div>
                </dl>
                {selected.detail && <p className="muted admin-user-detail-notes">{selected.detail}</p>}
                <div className="teacher-list-detail-actions">
                  <Link className="button primary" to={`/admin/users/${encodeURIComponent(selected.email)}/edit`}>
                    <TranslatedText>{tr("Edit account")}</TranslatedText>
                  </Link>
                </div>
              </>
            ) : (
              <p className="muted"><TranslatedText>{tr("Select a user to view details.")}</TranslatedText></p>
            )}
          </aside>
        </div>
      </div>
      {dialog && (
        <AddUserDialog
          onClose={() => setDialog(false)}
          onAdd={(user) => {
            focusEmail.current = user.email;
            setSelectedEmail(user.email);
            setReloadKey(key => key + 1);
            setDialog(false);
            notify.success(tr(`${user.name} was added successfully.`));
          }}
        />
      )}
      {bulkImportDialog && (
        <BulkImportDialog
          onClose={() => setBulkImportDialog(false)}
          onSuccess={() => {
            setBulkImportDialog(false);
            setReloadKey(key => key + 1);
          }}
        />
      )}
    </section>
  );
}

export function AdminEditAccountPage() {
  const { t: tr } = useLanguage("admin");
  const { email: encodedEmail = "" } = useParams();
  const email = decodeURIComponent(encodedEmail);
  const navigate = useNavigate();

  const [currentUser, setCurrentUser] = useState<AdminUser | null>(null);
  const [name, setName] = useState("");
  const [accountEmail, setAccountEmail] = useState("");
  const [accountType, setAccountType] = useState<AdminUser["account_type"]>("student");
  const [status, setStatus] = useState<AdminUser["status"]>("Active");
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [loadError, setLoadError] = useState("");
  const [confirmDeactivationSave, setConfirmDeactivationSave] = useState(false);

  useEffect(() => {
    adminService.getUser(email).then(found => {
      setCurrentUser(found);
      setName(found.name);
      setAccountEmail(found.email);
      setAccountType(found.account_type);
      setStatus(found.status);
    }).catch(err => {
      // 404 leaves currentUser empty, which renders "Account not found".
      if (!(err instanceof ApiError && err.status === 404)) setLoadError(err instanceof Error ? err.message : "Could not load account.");
    }).finally(() => setLoading(false));
  }, [email]);

  if (loading) return <div className="admin-page"><Loading variant="form" sidebar={false} label={tr("Loading account…")} /></div>;
  if (loadError) return <div className="admin-page"><PageIntro title={tr("Could not load account")} /><Notice><TranslatedText>{tr(loadError)}</TranslatedText></Notice><Link className="button admin-button" to="/admin/users"><TranslatedText>{tr("Back to users")}</TranslatedText></Link></div>;
  if (!currentUser) return <div className="admin-page"><PageIntro title={tr("Account not found")} /><p className="admin-muted"><TranslatedText>{tr("This account may have been removed or its email has changed.")}</TranslatedText></p><Link className="button admin-button" to="/admin/users"><TranslatedText>{tr("Back to users")}</TranslatedText></Link></div>;

  async function persistAccount() {
    if (!currentUser) return;
    const nextName = name.trim();
    const nextEmail = accountEmail.trim().toLowerCase();
    if (!nextName || !nextEmail) { notify.error(tr("Name and email are required.")); return; }

    setConfirmDeactivationSave(false);
    setSaving(true);
    try {
      await adminService.updateUser(currentUser.email, {
        name: nextName,
        email: nextEmail,
        account_type: accountType,
        status
      });
      notify.success(tr(`Account updated for ${nextName}.`));
      navigate("/admin/users", { state: { selectedEmail: nextEmail } });
    } catch (err: any) {
      notify.fail(tr("Failed to update account."), err, tr);
      setSaving(false);
    }
  }

  function save(event: FormEvent) {
    event.preventDefault();
    if (currentUser?.status !== "Inactive" && status === "Inactive") {
      setConfirmDeactivationSave(true);
      return;
    }
    void persistAccount();
  }

  return <div className="admin-page">
    <div className="admin-edit-layout admin-account-edit-layout">
      <form className="admin-edit-form" onSubmit={save}>
        <div className="admin-account-form-header">
          <div><h1><TranslatedText>{tr("Account information")}</TranslatedText></h1><p className="admin-muted"><TranslatedText>{tr("Update this user’s profile, account type, and sign-in status.")}</TranslatedText></p></div>
          <Link className="button admin-button" to="/admin/users"><TranslatedText>{tr("Back to users")}</TranslatedText></Link>
        </div>
        <div className="admin-account-fields">
          <Field label={tr("FULL NAME")}><input value={name} onChange={(event) => setName(event.target.value)} required /></Field>
          <Field label={tr("EMAIL ADDRESS")}><input type="email" value={accountEmail} onChange={(event) => setAccountEmail(event.target.value)} required /></Field>
          <Field label={tr("ACCOUNT TYPE")}><Select value={accountType} onChange={(event) => setAccountType(event.target.value as AdminUser["account_type"])}><option value="student">{tr("Student")}</option><option value="staff">{tr("Staff")}</option></Select></Field>
          <Field label={tr("ROLES")}><p className="admin-muted" style={{ margin: 0 }}>{currentUser ? userRoleNames(currentUser) : "—"} · <Link to="/admin/roles"><TranslatedText>{tr("Manage roles")}</TranslatedText></Link></p></Field>
          <Field label={tr("ACCOUNT STATUS")}><Select value={status} onChange={(event) => setStatus(event.target.value as AdminUser["status"])}><option value="Active">{tr("Active")}</option><option value="Inactive">{tr("Inactive")}</option></Select></Field>
        </div>
        <div className="admin-edit-actions"><Link className="button admin-button" to="/admin/users"><TranslatedText>{tr("Cancel")}</TranslatedText></Link><button className="button primary admin-button" disabled={saving}><TranslatedText>{saving ? tr("Saving...") : tr("Save changes")}</TranslatedText></button></div>
      </form>
    </div>
    {confirmDeactivationSave && <Dialog title={tr("Deactivate account")} onClose={() => setConfirmDeactivationSave(false)} className="admin-dialog">
      <div className="admin-dialog-form">
        <p><TranslatedText>{tr("Save these changes and deactivate")}</TranslatedText> <strong>{currentUser.name}</strong> ({currentUser.email}<TranslatedText>{tr(")? They will no longer be able to sign in. Their classes and submissions will be retained.")}</TranslatedText></p>
        <div className="admin-dialog-actions"><button type="button" className="button" onClick={() => setConfirmDeactivationSave(false)}><TranslatedText>{tr("Cancel")}</TranslatedText></button><button type="button" className="button admin-reject-button" onClick={() => void persistAccount()}><TranslatedText>{tr("Save and deactivate")}</TranslatedText></button></div>
      </div>
    </Dialog>}
  </div>;
}
