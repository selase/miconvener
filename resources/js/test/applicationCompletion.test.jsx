import { describe, it, expect, vi, beforeEach } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import CompleteApplication from '@/Pages/Public/Events/CompleteApplication';

const form = vi.hoisted(() => ({ post: vi.fn(), data: null, errors: {} }));
vi.mock('@/Layouts/PublicLayout', () => ({ default: ({ children }) => children }));
vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');
    return {
        Head: () => null,
        useForm: (initial) => {
            const [data, setData] = useState(initial);
            form.data = data;
            return {
                data,
                setData: (key, value) => setData((current) => ({ ...current, [key]: value })),
                post: form.post,
                errors: form.errors,
                processing: false,
            };
        },
    };
});
const field = (key, type = 'text', extra = {}) => ({
    id: key,
    field_key: key,
    field_type: type,
    label: key,
    editable: true,
    ...extra,
});
const application = {
    event_name: 'Research cohort',
    applicant_name: 'Esi Owusu',
    option_name: 'Mentorship',
    phone: '0241234567',
    needs_phone: false,
    submit_url: '/completion',
    completed: false,
    answers: { recorded: 'Original answer', essay: 'Initial answer', mode: 'room', fee: 5000 },
    fields: [
        field('recorded', 'text', { editable: false }),
        field('mode', 'select', {
            editable: false,
            options: [{ value: 'room', label: 'In person' }],
        }),
        field('essay', 'textarea', {
            length_unit: 'words',
            min_length: 3,
            max_length: 20,
            is_required: true,
        }),
    ],
};

beforeEach(() => {
    form.errors = {};
    form.post.mockReset();
});

describe('application completion', () => {
    it('initializes editable answers and submits only editable fields without recorded phone or money', () => {
        render(<CompleteApplication application={application} />);
        expect(screen.getByText('Original answer')).toBeTruthy();
        expect(screen.getByText('In person')).toBeTruthy();
        expect(screen.queryByLabelText(/recorded/)).toBeNull();
        expect(screen.getByLabelText('essay *').value).toBe('Initial answer');
        fireEvent.change(screen.getByLabelText('essay *'), {
            target: { value: 'My updated answer' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Save application details' }));
        expect(form.post).toHaveBeenCalledWith('/completion');
        expect(form.data).toEqual({ form_answers: { essay: 'My updated answer' } });
    });

    it('uses recorded answers for conditions and updates visibility from editable answers', () => {
        render(
            <CompleteApplication
                application={{
                    ...application,
                    fields: [
                        ...application.fields,
                        field('onsite', 'text', {
                            conditional_logic: { depends_on_field: 'mode', value: 'room' },
                        }),
                        field('toggle', 'select', {
                            options: [
                                { value: 'yes', label: 'Yes' },
                                { value: 'no', label: 'No' },
                            ],
                        }),
                        field('followup', 'text', {
                            conditional_logic: { depends_on_field: 'toggle', value: 'yes' },
                        }),
                    ],
                }}
            />
        );
        expect(screen.getByLabelText('onsite')).toBeTruthy();
        expect(screen.queryByLabelText('followup')).toBeNull();
        fireEvent.change(screen.getByLabelText('toggle'), { target: { value: 'yes' } });
        expect(screen.getByLabelText('followup')).toBeTruthy();
        fireEvent.change(screen.getByLabelText('toggle'), { target: { value: 'no' } });
        expect(screen.queryByLabelText('followup')).toBeNull();
    });

    it('supports the legacy depends_on alias and prefers depends_on_field when both exist', () => {
        render(
            <CompleteApplication
                application={{
                    ...application,
                    fields: [
                        field('legacy', 'text', {
                            conditional_logic: { depends_on: 'mode', value: 'room' },
                        }),
                        field('legacy_hidden', 'text', {
                            conditional_logic: { depends_on: 'mode', value: 'remote' },
                        }),
                        field('preferred', 'text', {
                            conditional_logic: {
                                depends_on_field: 'mode',
                                depends_on: 'recorded',
                                value: 'room',
                            },
                        }),
                    ],
                }}
            />
        );
        expect(screen.getByLabelText('legacy')).toBeTruthy();
        expect(screen.queryByLabelText('legacy_hidden')).toBeNull();
        expect(screen.getByLabelText('preferred')).toBeTruthy();
    });

    it.each([
        ['not_equals', 'remote', true],
        ['is_empty', null, false],
        ['is_not_empty', null, true],
        ['in', ['room', 'remote'], true],
        ['equals', 'remote', false],
    ])('handles %s conditional rules', (operator, value, shown) => {
        render(
            <CompleteApplication
                application={{
                    ...application,
                    fields: [
                        field('conditional', 'text', {
                            conditional_logic: { depends_on_field: 'mode', operator, value },
                        }),
                    ],
                }}
            />
        );
        expect(!!screen.queryByLabelText('conditional')).toBe(shown);
    });

    it('counts words and associates server errors with the answer', () => {
        form.errors = { 'form_answers.essay': 'Write at least three words.' };
        render(<CompleteApplication application={application} />);
        expect(screen.getByText('2 / 20 words (minimum 3)')).toBeTruthy();
        const input = screen.getByLabelText('essay *');
        expect(input.getAttribute('aria-invalid')).toBe('true');
        expect(
            document.getElementById(input.getAttribute('aria-describedby')).textContent
        ).toContain('Write at least three words.');
        expect(input.getAttribute('maxlength')).toBeNull();
        fireEvent.change(input, { target: { value: 'One  two\nthree' } });
        expect(screen.getByText('3 / 20 words (minimum 3)')).toBeTruthy();
    });

    it('supports all editable controls and includes phone only when needed', () => {
        render(
            <CompleteApplication
                application={{
                    ...application,
                    needs_phone: true,
                    fields: [
                        field('section', 'heading'),
                        field('email', 'email'),
                        field('count', 'number'),
                        field('choice', 'radio', { options: [{ value: 'a', label: 'Choice A' }] }),
                        field('checks', 'checkbox', {
                            options: [{ value: 'b', label: 'Choice B' }],
                        }),
                    ],
                }}
            />
        );
        expect(screen.getByRole('heading', { name: 'section' })).toBeTruthy();
        fireEvent.change(screen.getByLabelText('Phone number'), {
            target: { value: '0240000000' },
        });
        fireEvent.change(screen.getByLabelText('email'), { target: { value: 'esi@example.com' } });
        fireEvent.change(screen.getByLabelText('count'), { target: { value: '2' } });
        fireEvent.click(screen.getByLabelText('Choice A'));
        fireEvent.click(screen.getByLabelText('checks'));
        expect(form.data).toEqual({
            phone: '0240000000',
            form_answers: { email: 'esi@example.com', count: '2', choice: 'a', checks: true },
        });
        fireEvent.click(screen.getByLabelText('checks'));
        expect(form.data.form_answers.checks).toBe(false);
    });

    it('allows an optional phone to be left blank', () => {
        const { container } = render(
            <CompleteApplication
                application={{
                    ...application,
                    phone: null,
                    needs_phone: true,
                    phone_required: false,
                    fields: [],
                }}
            />
        );
        const phone = screen.getByLabelText('Phone number');
        expect(phone.required).toBe(false);
        expect(phone.value).toBe('');
        expect(container.querySelector('form').checkValidity()).toBe(true);
        fireEvent.click(screen.getByRole('button', { name: 'Save application details' }));
        expect(form.post).toHaveBeenCalledWith('/completion');
        expect(form.data).toEqual({ form_answers: {}, phone: '' });
    });

    it('requires phone only when the backend marks it required', () => {
        render(
            <CompleteApplication
                application={{
                    ...application,
                    phone: null,
                    needs_phone: true,
                    phone_required: true,
                }}
            />
        );
        expect(screen.getByLabelText('Phone number').required).toBe(true);
    });

    it('has no phone input or phone payload when phone collection is hidden', () => {
        render(
            <CompleteApplication
                application={{
                    ...application,
                    phone: null,
                    needs_phone: false,
                    phone_required: true,
                }}
            />
        );
        expect(screen.queryByLabelText('Phone number')).toBeNull();
        expect(Object.hasOwn(form.data, 'phone')).toBe(false);
    });

    it('renders unavailable requests safely without any form or action', () => {
        const message = 'This request is no longer available. <script>alert(1)</script>';
        const { container } = render(
            <CompleteApplication
                application={{ event_name: 'Research cohort', unavailable: true, message }}
            />
        );
        expect(screen.getByRole('status').textContent).toBe(message);
        expect(container.querySelector('script')).toBeNull();
        expect(container.querySelector('form')).toBeNull();
        expect(screen.queryByRole('button')).toBeNull();
        expect(form.post).not.toHaveBeenCalled();
    });

    it('shows a completed state with no form or action', () => {
        const { container } = render(
            <CompleteApplication application={{ ...application, completed: true }} />
        );
        expect(screen.getByRole('status').textContent).toContain('saved');
        expect(screen.getByRole('status').textContent).toContain('Contact the organizer');
        expect(screen.getByRole('status').textContent).not.toContain('awaiting');
        expect(container.querySelector('form')).toBeNull();
        expect(screen.queryByRole('button')).toBeNull();
    });
});
