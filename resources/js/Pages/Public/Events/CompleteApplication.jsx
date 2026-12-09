import { Head, useForm } from '@inertiajs/react';
import PublicLayout from '@/Layouts/PublicLayout';
import Button from '@/Components/Console/Button';
import Input from '@/Components/Console/Input';
import Select from '@/Components/Console/Select';

function visible(field, answers) {
    const rule = field.conditional_logic;
    const parent = rule?.depends_on_field ?? rule?.depends_on;
    if (!parent) return true;
    const value = answers[parent];
    const empty =
        value == null || value === '' || value === false || (Array.isArray(value) && !value.length);
    switch (rule.operator) {
        case 'is_empty':
            return empty;
        case 'is_not_empty':
            return !empty;
        case 'not_equals':
            return String(value ?? '') !== String(rule.value ?? '');
        case 'in':
            return (Array.isArray(rule.value) ? rule.value : [rule.value])
                .map(String)
                .includes(String(value ?? ''));
        default:
            return String(value ?? '') === String(rule.value ?? '');
    }
}

export default function CompleteApplication({ application }) {
    const fields = application.fields ?? [];
    const editable = fields.filter((field) => field.editable && field.field_type !== 'heading');
    const { data, setData, post, processing, errors } = useForm({
        form_answers: Object.fromEntries(
            editable.map((field) => [
                field.field_key,
                application.answers?.[field.field_key] ??
                    (field.field_type === 'checkbox' ? false : ''),
            ])
        ),
        ...(application.needs_phone ? { phone: '' } : {}),
    });
    const answers = { ...application.answers, ...data.form_answers };
    const update = (key, value) => setData('form_answers', { ...data.form_answers, [key]: value });

    return (
        <PublicLayout>
            <Head title="Complete your application" />
            <main className="mx-auto max-w-2xl space-y-6 px-4 py-12">
                <header className="space-y-2">
                    <p className="text-sm text-ink-secondary">{application.event_name}</p>
                    <h1 className="text-2xl font-semibold text-ink">Complete your application</h1>
                    <p className="text-ink">{application.applicant_name}</p>
                    {application.option_name && (
                        <p className="text-sm text-ink-secondary">{application.option_name}</p>
                    )}
                </header>
                {application.unavailable ? (
                    <p role="status" className="rounded-lg border border-border p-4 text-ink">
                        {application.message}
                    </p>
                ) : application.completed ? (
                    <p role="status" className="rounded-lg border border-border p-4 text-ink">
                        Your application details have been saved. Contact the organizer if you have
                        further questions.
                    </p>
                ) : (
                    <form
                        className="space-y-6"
                        onSubmit={(event) => {
                            event.preventDefault();
                            post(application.submit_url);
                        }}
                    >
                        <p className="text-sm text-ink-secondary">
                            Please complete the requested details. Previously recorded answers are
                            shown for reference.
                        </p>
                        {Object.keys(errors).length > 0 && (
                            <p role="alert" className="text-sm text-danger-fg">
                                Please check the details below.{' '}
                                {errors.form_answers || errors.application || ''}
                            </p>
                        )}
                        {application.needs_phone ? (
                            <Input
                                label="Phone number"
                                type="tel"
                                autoComplete="tel"
                                required={!!application.phone_required}
                                value={data.phone}
                                onChange={(event) => setData('phone', event.target.value)}
                                error={errors.phone}
                            />
                        ) : (
                            application.phone && (
                                <div>
                                    <h2 className="text-sm font-medium text-ink">
                                        Phone number (recorded)
                                    </h2>
                                    <p className="text-sm text-ink-secondary">
                                        {application.phone}
                                    </p>
                                </div>
                            )
                        )}
                        {fields
                            .filter((field) => visible(field, answers))
                            .map((field) => {
                                const key = field.field_key;
                                const id = `answer-${field.id ?? key}`;
                                const value = answers[key];
                                if (field.field_type === 'heading')
                                    return (
                                        <section key={id}>
                                            <h2 className="text-lg font-semibold text-ink">
                                                {field.label}
                                            </h2>
                                            {field.help_text && (
                                                <p className="text-sm text-ink-secondary">
                                                    {field.help_text}
                                                </p>
                                            )}
                                        </section>
                                    );
                                if (!field.editable) {
                                    const display = (entry) =>
                                        field.options?.find(
                                            (option) => String(option.value) === String(entry)
                                        )?.label ??
                                        (typeof entry === 'boolean'
                                            ? entry
                                                ? 'Yes'
                                                : 'No'
                                            : String(entry ?? 'Not answered'));
                                    return (
                                        <div key={id}>
                                            <h2 className="text-sm font-medium text-ink">
                                                {field.label} (recorded)
                                            </h2>
                                            <p className="whitespace-pre-wrap text-sm text-ink-secondary">
                                                {Array.isArray(value)
                                                    ? value.map(display).join(', ') ||
                                                      'Not answered'
                                                    : display(value)}
                                            </p>
                                        </div>
                                    );
                                }
                                const error =
                                    errors[`form_answers.${key}`] ||
                                    Object.entries(errors).find(([name]) =>
                                        name.startsWith(`form_answers.${key}.`)
                                    )?.[1];
                                const text = String(value ?? '').trim();
                                const words = field.length_unit === 'words';
                                const count = words
                                    ? text.split(/\s+/).filter(Boolean).length
                                    : text.length;
                                const max =
                                    field.max_length ?? (!words ? field.max_characters : null);
                                const counted =
                                    ['text', 'email', 'textarea'].includes(field.field_type) &&
                                    (words || field.min_length || max);
                                const props = {
                                    id,
                                    required: !!field.is_required,
                                    'aria-invalid': !!error,
                                    'aria-describedby': `${id}-help`,
                                    value: value ?? '',
                                    onChange: (event) => update(key, event.target.value),
                                };
                                const label = `${field.label}${field.is_required ? ' *' : ''}`;
                                return (
                                    <div key={id} className="space-y-2">
                                        {field.field_type === 'select' ? (
                                            <Select {...props} label={label}>
                                                <option value="">Choose an option</option>
                                                {(field.options ?? []).map((option) => (
                                                    <option key={option.value} value={option.value}>
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </Select>
                                        ) : field.field_type === 'checkbox' ? (
                                            <label className="flex items-center gap-2 text-sm text-ink">
                                                <input
                                                    id={id}
                                                    type="checkbox"
                                                    checked={Boolean(value)}
                                                    required={!!field.is_required}
                                                    onChange={(event) =>
                                                        update(key, event.target.checked)
                                                    }
                                                    aria-describedby={`${id}-help`}
                                                    aria-invalid={!!error}
                                                />
                                                {label}
                                            </label>
                                        ) : field.field_type === 'radio' ? (
                                            <fieldset
                                                aria-describedby={`${id}-help`}
                                                aria-invalid={!!error}
                                            >
                                                <legend className="mb-2 text-sm font-medium text-ink">
                                                    {label}
                                                </legend>
                                                {(field.options ?? []).map((option, index) => (
                                                    <label
                                                        key={option.value}
                                                        className="flex items-center gap-2 py-1 text-sm text-ink"
                                                    >
                                                        <input
                                                            type={field.field_type}
                                                            name={id}
                                                            value={option.value}
                                                            required={
                                                                field.field_type === 'radio' &&
                                                                !!field.is_required
                                                            }
                                                            checked={value === option.value}
                                                            onChange={() =>
                                                                update(key, option.value)
                                                            }
                                                            aria-describedby={`${id}-help`}
                                                            aria-invalid={!!error}
                                                            id={`${id}-${index}`}
                                                        />
                                                        {option.label}
                                                    </label>
                                                ))}
                                            </fieldset>
                                        ) : field.field_type === 'textarea' ? (
                                            <>
                                                <label
                                                    htmlFor={id}
                                                    className="block text-sm font-medium text-ink"
                                                >
                                                    {label}
                                                </label>
                                                <textarea
                                                    {...props}
                                                    rows={5}
                                                    maxLength={
                                                        words
                                                            ? (field.max_characters ?? undefined)
                                                            : (max ?? undefined)
                                                    }
                                                    className="w-full rounded-lg border border-border px-3 py-2 text-sm text-ink focus:border-accent focus:outline-none"
                                                />
                                            </>
                                        ) : (
                                            <Input
                                                {...props}
                                                label={label}
                                                type={
                                                    ['text', 'email', 'number'].includes(
                                                        field.field_type
                                                    )
                                                        ? field.field_type
                                                        : 'text'
                                                }
                                                maxLength={
                                                    words
                                                        ? (field.max_characters ?? undefined)
                                                        : (max ?? undefined)
                                                }
                                            />
                                        )}
                                        <div
                                            id={`${id}-help`}
                                            className="space-y-1 text-xs text-ink-secondary"
                                        >
                                            {field.help_text && <p>{field.help_text}</p>}
                                            {counted && (
                                                <p aria-live="polite">
                                                    {count}
                                                    {max ? ` / ${max}` : ''}{' '}
                                                    {words ? 'words' : 'characters'}
                                                    {field.min_length
                                                        ? ` (minimum ${field.min_length})`
                                                        : ''}
                                                </p>
                                            )}
                                            {error && <p className="text-danger-fg">{error}</p>}
                                        </div>
                                    </div>
                                );
                            })}
                        <Button type="submit" variant="primary" disabled={processing}>
                            {processing ? 'Saving…' : 'Save application details'}
                        </Button>
                    </form>
                )}
            </main>
        </PublicLayout>
    );
}
