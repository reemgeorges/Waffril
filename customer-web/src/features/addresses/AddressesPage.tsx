import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import type { Address } from '@/shared/api/types';
import { isApiError } from '@/shared/api/errors';
import { ConfirmDialog, Modal } from '@/shared/ui/Dialog';
import { TextArea, TextField } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { Chip, EmptyState, PageHeader, QueryView, useErrorMessage } from '@/shared/ui/kit';
import { Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { useAddressMutations, useAddresses, type AddressInput } from './api';
import { LocationPicker, type PickedLocation } from './LocationPicker';

/** The "Home" label in either language (handoff 02 F12: the label is a free string). */
const HOME_LABELS = new Set(['المنزل', 'Home']);

export function AddressesPage() {
  const { t } = useTranslation();
  const addresses = useAddresses();
  const [editing, setEditing] = useState<Address | 'new' | null>(null);
  const [deleting, setDeleting] = useState<Address | null>(null);
  const { remove, makeDefault } = useAddressMutations();
  const toast = useToast();
  const errorMessage = useErrorMessage();

  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader
        title={t('addressesTitle')}
        subtitle={t('addressesSubtitle')}
        back="/account"
        actions={
          <button type="button" className="btn-primary btn-sm" onClick={() => setEditing('new')}>
            <Icon name="plus" className="size-4" />
            <span className="sr-only sm:not-sr-only">{t('addressAddTitle')}</span>
          </button>
        }
      />
      <QueryView
        query={addresses}
        isEmpty={(list) => list.length === 0}
        empty={
          <EmptyState
            title={t('addressesEmptyTitle')}
            body={t('addressesEmptyBody')}
            action={
              <button type="button" className="btn-primary" onClick={() => setEditing('new')}>
                {t('addressAdd')}
              </button>
            }
          />
        }
      >
        {(list) => (
          <ul className="flex flex-col gap-3">
            {list.map((address) => (
              <li key={address.id} className="card flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                <div className="flex min-w-0 flex-1 items-start gap-3">
                  <span className="mt-0.5 rounded-chip bg-chip p-2 text-accent">
                    <Icon name="pin" />
                  </span>
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <h2 className="font-bold break-words">{address.label || t('addressUntitled')}</h2>
                      {address.is_default ? <Chip tone="success">{t('addressSelected')}</Chip> : null}
                    </div>
                    <p className="text-sm break-words text-muted">
                      {[address.address_line, address.details, address.city?.name].filter(Boolean).join(' · ')}
                    </p>
                  </div>
                </div>
                <div className="flex flex-wrap gap-1">
                  {!address.is_default ? (
                    <button
                      type="button"
                      className="btn-secondary btn-sm"
                      disabled={makeDefault.isPending}
                      onClick={() =>
                        makeDefault.mutate(address.id, {
                          onSuccess: () => toast.show(t('addressSaved')),
                          onError: (e) => toast.show(errorMessage(e), 'error'),
                        })
                      }
                    >
                      {t('addressSetDefault')}
                    </button>
                  ) : null}
                  <button
                    type="button"
                    className="btn-ghost"
                    aria-label={`${t('addressEdit')}: ${address.label ?? ''}`}
                    onClick={() => setEditing(address)}
                  >
                    <Icon name="edit" />
                  </button>
                  <button
                    type="button"
                    className="btn-ghost text-danger"
                    aria-label={`${t('addressDelete')}: ${address.label ?? ''}`}
                    onClick={() => setDeleting(address)}
                  >
                    <Icon name="trash" />
                  </button>
                </div>
              </li>
            ))}
          </ul>
        )}
      </QueryView>

      {editing ? (
        <AddressFormDialog
          address={editing === 'new' ? null : editing}
          isFirst={!addresses.data?.length}
          onClose={() => setEditing(null)}
        />
      ) : null}

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title={t('addressDeleteTitle')}
        body={t('addressDeleteBody')}
        confirmLabel={t('delete')}
        danger
        busy={remove.isPending}
        onConfirm={() => {
          if (!deleting) return;
          remove.mutate(deleting.id, {
            onSuccess: () => {
              toast.show(t('addressDeleted'));
              setDeleting(null);
            },
            onError: (e) => toast.show(errorMessage(e), 'error'),
          });
        }}
      />
    </div>
  );
}

export function AddressFormDialog({
  address,
  isFirst,
  onClose,
  onSaved,
}: {
  address: Address | null;
  isFirst: boolean;
  onClose: () => void;
  onSaved?: (address: Address) => void;
}) {
  const { t } = useTranslation();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const { create, update } = useAddressMutations();
  const initialType = !address || HOME_LABELS.has(address.label ?? '') ? 'home' : 'custom';
  const [type, setType] = useState<'home' | 'custom'>(address ? initialType : 'home');
  const [customLabel, setCustomLabel] = useState(initialType === 'custom' ? (address?.label ?? '') : '');
  const [line, setLine] = useState(address?.address_line ?? '');
  const [details, setDetails] = useState(address?.details ?? '');
  const [isDefault, setIsDefault] = useState(address?.is_default ?? isFirst);
  const [location, setLocation] = useState<
    PickedLocation | { lat: number; lng: number; city: { name: string } | null } | null
  >(address ? { lat: Number(address.lat), lng: Number(address.lng), city: address.city } : null);
  const [picking, setPicking] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const busy = create.isPending || update.isPending;

  async function submit(event: FormEvent) {
    event.preventDefault();
    const next: Record<string, string> = {};
    if (type === 'custom' && !customLabel.trim()) next.label = t('fieldRequiredError');
    if (!line.trim()) next.line = t('fieldRequiredError');
    if (!location) next.location = t('addressLocationRequired');
    setErrors(next);
    if (Object.keys(next).length || !location) return;
    const input: AddressInput = {
      label: type === 'home' ? t('addressTypeHome') : customLabel.trim(),
      address_line: line.trim(),
      details: details.trim() || null,
      lat: location.lat,
      lng: location.lng,
      is_default: isDefault,
    };
    setFormError(null);
    try {
      const result = address ? await update.mutateAsync({ id: address.id, input }) : await create.mutateAsync(input);
      toast.show(t('addressSaved'));
      onSaved?.(result.address);
      onClose();
    } catch (e) {
      if (isApiError(e) && e.fieldErrors) {
        const fe = e.fieldErrors;
        setErrors({
          ...(fe.label?.[0] ? { label: fe.label[0] } : {}),
          ...(fe.address_line?.[0] ? { line: fe.address_line[0] } : {}),
          ...(fe.lat?.[0] || fe.lng?.[0] ? { location: fe.lat?.[0] ?? fe.lng?.[0] ?? '' } : {}),
        });
      }
      setFormError(errorMessage(e));
    }
  }

  return (
    <Modal
      open
      onOpenChange={(open) => !open && onClose()}
      title={picking ? t('locationTitle') : address ? t('addressEditTitle') : t('addressAddTitle')}
      wide
    >
      {picking ? (
        <LocationPicker
          initial={location ? { lat: location.lat, lng: location.lng } : null}
          onCancel={() => setPicking(false)}
          onConfirm={(picked) => {
            setLocation(picked);
            setErrors((prev) => Object.fromEntries(Object.entries(prev).filter(([k]) => k !== 'location')));
            setPicking(false);
          }}
        />
      ) : (
        <form onSubmit={(e) => void submit(e)} noValidate className="flex flex-col gap-4">
          <p className="text-sm text-muted">{t('addressFormSubtitle')}</p>
          <fieldset className="flex flex-col gap-2">
            <legend className="mb-1.5 text-sm font-semibold">{t('addressTypeLabel')}</legend>
            <div className="flex gap-2">
              {(['home', 'custom'] as const).map((value) => (
                <label
                  key={value}
                  className={`btn-secondary btn-sm cursor-pointer has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-gold ${type === value ? 'border-primary bg-primary text-on-primary' : ''}`}
                >
                  <input
                    type="radio"
                    name="address-type"
                    value={value}
                    checked={type === value}
                    onChange={() => setType(value)}
                    className="sr-only"
                  />
                  {value === 'home' ? t('addressTypeHome') : t('addressTypeCustom')}
                </label>
              ))}
            </div>
          </fieldset>
          {type === 'custom' ? (
            <TextField
              label={t('addressNameLabel')}
              placeholder={t('addressNameHint')}
              value={customLabel}
              onChange={(e) => setCustomLabel(e.target.value)}
              maxLength={60}
              error={errors.label}
            />
          ) : null}
          <div className="flex flex-col gap-1.5">
            <span className="text-sm font-semibold">{t('addressLocationLabel')}</span>
            <button
              type="button"
              className={`btn-secondary justify-start ${errors.location ? 'border-danger' : ''}`}
              onClick={() => setPicking(true)}
              aria-describedby={errors.location ? 'loc-error' : undefined}
            >
              <Icon name="pin" />
              <span className="truncate">
                {location ? t('addressLocationSet', { city: location.city?.name ?? '' }) : t('addressPickOnMap')}
              </span>
            </button>
            {errors.location ? (
              <p id="loc-error" className="text-sm text-danger">
                {errors.location}
              </p>
            ) : null}
          </div>
          <TextField
            label={t('addressLineLabel')}
            placeholder={t('addressLineHint')}
            value={line}
            onChange={(e) => setLine(e.target.value)}
            maxLength={255}
            error={errors.line}
          />
          <TextArea
            label={t('addressDetailsLabel')}
            placeholder={t('addressDetailsHint')}
            optionalLabel={t('fieldOptional')}
            value={details}
            onChange={(e) => setDetails(e.target.value)}
            maxLength={500}
          />
          <label className="flex items-center gap-3">
            <input
              type="checkbox"
              className="size-5 accent-[var(--wf-primary)]"
              checked={isDefault}
              onChange={(e) => setIsDefault(e.target.checked)}
            />
            <span>{t('addressMakeDefault')}</span>
          </label>
          <p className="text-xs text-muted">{t('addressFormHelper')}</p>
          {formError ? (
            <p role="alert" className="text-sm text-danger">
              {formError}
            </p>
          ) : null}
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" className="btn-secondary" onClick={onClose}>
              {t('cancel')}
            </button>
            <button type="submit" className="btn-primary" disabled={busy} aria-busy={busy}>
              {busy ? <Spinner className="size-4" /> : null}
              {t('addressSave')}
            </button>
          </div>
        </form>
      )}
    </Modal>
  );
}
