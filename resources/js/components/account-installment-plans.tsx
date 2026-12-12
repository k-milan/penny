import InstallmentPlanController from '@/actions/App/Http/Controllers/InstallmentPlanController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { formatPhpMoney } from '@/lib/format';
import { router, useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';

export type InstallmentPlan = {
    id: number;
    description: string;
    allocation_name: string;
    installment_fee: string;
    monthly_interest: string;
    monthly_charge: string;
    reserved_principal: string;
    conversion_credit_id: number | null;
    interest_in_credit: boolean;
    installment_count: number;
    posted_count: number;
    next_due_on: string | null;
    legacy_posted_count: number;
    payments: {
        number: number;
        date: string;
        amount: string;
        status: 'posted' | 'removed' | 'scheduled';
    }[];
};

export function AccountInstallmentPlans({
    account,
    allocations,
    plans,
    today,
}: {
    account: number;
    allocations: { id: number; name: string }[];
    plans: InstallmentPlan[];
    today: string;
}) {
    const [open, setOpen] = useState(false);
    const [stopping, setStopping] = useState<InstallmentPlan | null>(null);
    const [rescheduling, setRescheduling] = useState<InstallmentPlan | null>(
        null,
    );
    const scheduleForm = useForm({ next_due_on: '' });
    const form = useForm({
        description: '',
        amount: '',
        allocation_id: '',
        conversion_credit_id: '',
        installment_count: '',
        first_due_on: today,
        installment_fee: '',
        monthly_interest: '',
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post(InstallmentPlanController.store({ account }).url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    }

    function reschedule(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!rescheduling) return;

        scheduleForm.patch(
            InstallmentPlanController.reschedule({
                account,
                installmentPlan: rescheduling.id,
            }).url,
            { preserveScroll: true, onSuccess: () => setRescheduling(null) },
        );
    }

    function stop(plan: InstallmentPlan) {
        router.patch(
            InstallmentPlanController.stop({
                account,
                installmentPlan: plan.id,
            }).url,
            {},
            { preserveScroll: true, onSuccess: () => setStopping(null) },
        );
    }

    return (
        <section
            className="rounded-md border p-4"
            aria-label="Installment plans"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold">Installments</h2>
                <Dialog open={open} onOpenChange={setOpen}>
                    <DialogTrigger asChild>
                        <Button variant="outline" size="sm">
                            Add installment plan
                        </Button>
                    </DialogTrigger>
                    <DialogContent
                        aria-describedby={undefined}
                        className="max-h-[90dvh] overflow-y-auto"
                    >
                        <DialogHeader>
                            <DialogTitle>Add installment plan</DialogTitle>
                            <p className="text-sm text-muted-foreground">
                                All scheduled principal is reserved from the
                                chosen allocation now. Interest and fees reduce
                                it when posted. For a balance conversion, record
                                the card credit once against this same
                                allocation and link it below.
                            </p>
                        </DialogHeader>
                        <form className="space-y-4" onSubmit={submit}>
                            {Number(form.data.amount) > 0 &&
                                Number(form.data.installment_count) > 0 && (
                                    <p className="text-sm font-medium">
                                        {formatPhpMoney(
                                            (
                                                Number(form.data.amount) *
                                                Number(
                                                    form.data.installment_count,
                                                )
                                            ).toFixed(2),
                                        )}{' '}
                                        will be reserved
                                    </p>
                                )}
                            <label className="block space-y-1 text-sm">
                                <span>
                                    Conversion credit transaction ID (optional)
                                </span>
                                <Input
                                    type="number"
                                    min="1"
                                    value={form.data.conversion_credit_id}
                                    onChange={(event) =>
                                        form.setData(
                                            'conversion_credit_id',
                                            event.target.value,
                                        )
                                    }
                                />
                            </label>
                            <label className="block space-y-1 text-sm">
                                <span>Description</span>
                                <Input
                                    required
                                    maxLength={255}
                                    value={form.data.description}
                                    onChange={(event) =>
                                        form.setData(
                                            'description',
                                            event.target.value,
                                        )
                                    }
                                />
                            </label>
                            <label className="block space-y-1 text-sm">
                                <span>Monthly principal</span>
                                <Input
                                    required
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    value={form.data.amount}
                                    onChange={(event) =>
                                        form.setData(
                                            'amount',
                                            event.target.value,
                                        )
                                    }
                                />
                            </label>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <label className="block space-y-1 text-sm">
                                    <span>One-time fee (optional)</span>
                                    <Input
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        value={form.data.installment_fee}
                                        onChange={(event) =>
                                            form.setData(
                                                'installment_fee',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </label>
                                <label className="block space-y-1 text-sm">
                                    <span>Monthly interest (optional)</span>
                                    <Input
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        value={form.data.monthly_interest}
                                        onChange={(event) =>
                                            form.setData(
                                                'monthly_interest',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </label>
                            </div>
                            <label className="block space-y-1 text-sm">
                                <span>Allocation</span>
                                <select
                                    className="h-9 w-full rounded-md border bg-background px-3"
                                    required
                                    value={form.data.allocation_id}
                                    onChange={(event) =>
                                        form.setData(
                                            'allocation_id',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">Choose allocation</option>
                                    {allocations.map((allocation) => (
                                        <option
                                            key={allocation.id}
                                            value={allocation.id}
                                        >
                                            {allocation.name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block space-y-1 text-sm">
                                <span>Remaining months</span>
                                <Input
                                    required
                                    type="number"
                                    min="1"
                                    max="120"
                                    value={form.data.installment_count}
                                    onChange={(event) =>
                                        form.setData(
                                            'installment_count',
                                            event.target.value,
                                        )
                                    }
                                />
                            </label>
                            <label className="block space-y-1 text-sm">
                                <span>First charge date</span>
                                <Input
                                    required
                                    type="date"
                                    min={today}
                                    value={form.data.first_due_on}
                                    onChange={(event) =>
                                        form.setData(
                                            'first_due_on',
                                            event.target.value,
                                        )
                                    }
                                />
                            </label>
                            {form.hasErrors && (
                                <ul
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {Object.entries(form.errors).map(
                                        ([field, message]) => (
                                            <li key={field}>{message}</li>
                                        ),
                                    )}
                                </ul>
                            )}
                            <DialogFooter>
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    Save plan
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            </div>

            {plans.length === 0 ? (
                <p className="mt-2 text-sm text-muted-foreground">
                    No installment plans.
                </p>
            ) : (
                <ul className="mt-3 divide-y">
                    {plans.map((plan) => (
                        <li
                            key={plan.id}
                            className="grid grid-cols-1 gap-2 py-2 sm:grid-cols-[1fr_auto]"
                        >
                            <div>
                                <p className="text-sm font-medium">
                                    {plan.description}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {formatPhpMoney(plan.monthly_charge)}{' '}
                                    monthly ·{' '}
                                    {plan.interest_in_credit
                                        ? 'Fully reserved'
                                        : plan.conversion_credit_id
                                          ? 'Interest and fees from ' +
                                            plan.allocation_name
                                          : plan.allocation_name}{' '}
                                    · {plan.posted_count} of{' '}
                                    {plan.installment_count} posted
                                </p>
                                {Number(plan.reserved_principal) > 0 && (
                                    <p className="text-sm font-medium">
                                        {formatPhpMoney(
                                            plan.reserved_principal,
                                        )}{' '}
                                        reserved
                                    </p>
                                )}
                                {(Number(plan.installment_fee) > 0 ||
                                    Number(plan.monthly_interest) > 0) && (
                                    <p className="text-sm text-muted-foreground">
                                        {Number(plan.monthly_interest) > 0 && (
                                            <span>
                                                {formatPhpMoney(
                                                    plan.monthly_interest,
                                                )}{' '}
                                                monthly interest
                                            </span>
                                        )}
                                        {Number(plan.installment_fee) > 0 && (
                                            <span>
                                                {Number(plan.monthly_interest) >
                                                    0 && ' · '}
                                                {formatPhpMoney(
                                                    plan.installment_fee,
                                                )}{' '}
                                                one-time fee
                                            </span>
                                        )}
                                    </p>
                                )}
                                <p className="text-sm text-muted-foreground">
                                    {plan.next_due_on ? (
                                        <>
                                            Next charge{' '}
                                            <time dateTime={plan.next_due_on}>
                                                {plan.next_due_on}
                                            </time>
                                        </>
                                    ) : plan.posted_count ===
                                      plan.installment_count ? (
                                        'Complete'
                                    ) : (
                                        'Stopped'
                                    )}
                                </p>
                            </div>
                            {plan.next_due_on && (
                                <div className="flex gap-1">
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => {
                                            scheduleForm.clearErrors();
                                            scheduleForm.setData(
                                                'next_due_on',
                                                plan.next_due_on ?? today,
                                            );
                                            setRescheduling(plan);
                                        }}
                                    >
                                        Change date
                                    </Button>
                                    {!plan.conversion_credit_id && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => setStopping(plan)}
                                        >
                                            Stop plan
                                        </Button>
                                    )}
                                </div>
                            )}
                            {(plan.payments.length > 0 ||
                                plan.legacy_posted_count > 0) && (
                                <details className="sm:col-span-2">
                                    <summary className="w-fit cursor-pointer text-sm font-medium">
                                        Payment schedule
                                    </summary>
                                    {plan.legacy_posted_count > 0 && (
                                        <p className="mt-2 text-sm text-muted-foreground">
                                            {plan.legacy_posted_count} earlier{' '}
                                            {plan.legacy_posted_count === 1
                                                ? 'charge was'
                                                : 'charges were'}{' '}
                                            posted before payment history was
                                            available.
                                        </p>
                                    )}
                                    {plan.payments.length > 0 && (
                                        <div className="mt-2 overflow-x-auto">
                                            <table className="w-full text-left text-sm">
                                                <thead className="border-b text-muted-foreground">
                                                    <tr>
                                                        <th
                                                            scope="col"
                                                            className="p-2"
                                                        >
                                                            Installment
                                                        </th>
                                                        <th
                                                            scope="col"
                                                            className="p-2"
                                                        >
                                                            Charge date
                                                        </th>
                                                        <th
                                                            scope="col"
                                                            className="p-2 text-right"
                                                        >
                                                            Amount
                                                        </th>
                                                        <th
                                                            scope="col"
                                                            className="p-2"
                                                        >
                                                            Status
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y">
                                                    {plan.payments.map(
                                                        (payment) => (
                                                            <tr
                                                                key={
                                                                    payment.number
                                                                }
                                                            >
                                                                <td className="p-2">
                                                                    {
                                                                        payment.number
                                                                    }
                                                                </td>
                                                                <td className="p-2">
                                                                    <time
                                                                        dateTime={
                                                                            payment.date
                                                                        }
                                                                    >
                                                                        {
                                                                            payment.date
                                                                        }
                                                                    </time>
                                                                </td>
                                                                <td className="p-2 text-right tabular-nums">
                                                                    {formatPhpMoney(
                                                                        payment.amount,
                                                                    )}
                                                                </td>
                                                                <td className="p-2">
                                                                    {payment.status ===
                                                                    'posted'
                                                                        ? 'Posted automatically'
                                                                        : payment.status ===
                                                                            'removed'
                                                                          ? 'Transaction removed'
                                                                          : 'Scheduled'}
                                                                </td>
                                                            </tr>
                                                        ),
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}
                                </details>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            <Dialog
                open={rescheduling !== null}
                onOpenChange={(nextOpen) => {
                    if (!nextOpen) setRescheduling(null);
                }}
            >
                <DialogContent aria-describedby={undefined}>
                    <DialogHeader>
                        <DialogTitle>Change installment date</DialogTitle>
                    </DialogHeader>
                    <form className="space-y-4" onSubmit={reschedule}>
                        <label className="block space-y-1 text-sm">
                            <span>Next charge date</span>
                            <Input
                                type="date"
                                required
                                min={today}
                                value={scheduleForm.data.next_due_on}
                                onChange={(event) =>
                                    scheduleForm.setData(
                                        'next_due_on',
                                        event.target.value,
                                    )
                                }
                            />
                        </label>
                        <p className="text-sm text-muted-foreground">
                            Future charges use this day of the month.
                        </p>
                        {scheduleForm.errors.next_due_on && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {scheduleForm.errors.next_due_on}
                            </p>
                        )}
                        <DialogFooter>
                            <Button disabled={scheduleForm.processing}>
                                Save date
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={stopping !== null}
                onOpenChange={(nextOpen) => {
                    if (!nextOpen) setStopping(null);
                }}
            >
                <DialogContent aria-describedby={undefined}>
                    <DialogHeader>
                        <DialogTitle>
                            Stop future charges for {stopping?.description} and
                            release{' '}
                            {stopping &&
                                formatPhpMoney(
                                    stopping.reserved_principal,
                                )}{' '}
                            back to {stopping?.allocation_name}?
                        </DialogTitle>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setStopping(null)}
                        >
                            Keep plan
                        </Button>
                        <Button
                            variant="destructive"
                            onClick={() => {
                                if (stopping) stop(stopping);
                            }}
                        >
                            Stop plan
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </section>
    );
}
