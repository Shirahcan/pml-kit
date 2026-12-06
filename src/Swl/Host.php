<?php

namespace Shirahcan\Pml\Swl;

/**
 * What a product plugs into an SWL run (disposable helpers 02b). The runner never touches a database, a model or a
 * mailer itself: every read and write goes through here, and the product enforces its own rules (scoping, policies,
 * write rules), so a helper can only ever do what the signed-in person could do.
 *
 * Values crossing this seam are PSL values ({@see PslRecord}, {@see PslMap}, {@see PslList}, {@see Decimal}, string,
 * bool, null). Throw {@see SwlRefused} with a user-safe message to refuse; anything else thrown is a fault the
 * product should report.
 */
interface Host
{
    /** The signed-in person, as a record. */
    public function me(): PslRecord;

    /** Today for this person, YYYY-MM-DD (the product's clock and the person's timezone). */
    public function today(): string;

    /** @return list<string> the models a program may read (`db.<model>`) */
    public function models(): array;

    /** @return list<string> the domain actions a program may run (`actions.<name>()`) */
    public function actions(): array;

    /** @return list<string> the notification templates a program may send (`notify(person, template, data)`) */
    public function templates(): array;

    /**
     * Records of `$model` the person can see, matching `$where` (field => value, equality), at most `$limit`.
     *
     * @param  array<string, mixed>  $where
     * @return list<PslRecord>
     */
    public function query(string $model, array $where, ?string $order, int $limit): array;

    /** One record by id, or null when it does not exist or the person cannot see it. */
    public function find(string $model, string $id): ?PslRecord;

    /**
     * Follow a relation (`case.client`), scoped like a query: a record, a list of records, or null. Null too for a
     * name that is neither a field nor an allowed relation. ⚠ A FIELD of the same name wins (it is read first), so a
     * record must not expose its foreign keys (`client_id` is fine, `client` as a raw id would hide the relation).
     */
    public function relation(PslRecord $record, string $name): PslRecord|PslList|null;

    /**
     * Change fields of a record under the model's write rules; refuse (SwlRefused) anything the rules do not allow.
     *
     * @param  array<string, mixed>  $fields
     */
    public function update(PslRecord $record, array $fields): PslRecord;

    /**
     * Run a registered domain action, which checks its own policy. ⚠ With `$dry` (a dry run) the action must only
     * CHECK (policy and preconditions, refusing as the live run would) and must NOT act: a rolled-back transaction
     * does not undo a calendar, a payment, an email or a queued job. Its step is then described as op `check`.
     *
     * @param  list<mixed>  $args
     */
    public function action(string $name, array $args, bool $dry): mixed;

    /**
     * Send a registered notification. Called only AFTER a live run commits (never in a dry run, never before).
     *
     * @param  array<string, mixed>  $data
     */
    public function notify(PslRecord $person, string $template, array $data): void;

    /** An amount written in a currency, the product's way (`money.format(1250, "CAD")`). */
    public function formatMoney(Decimal $amount, string $currency): string;

    /**
     * Run `$work` in ONE database transaction: commit when `$commit` and it returns, roll back when it throws or
     * when `$commit` is false (a dry run).
     */
    public function transaction(\Closure $work, bool $commit): mixed;

    /**
     * The plain line a step shows the person (the dry run's confirm card, the live run's receipt), in the product's
     * words: "Found 3 open cases", "Reassigned the case to Maria Garcia". Never a class, a table, a method or an id.
     *
     * @param  string  $op  query | find | update | action | check (an action in a dry run: "Would ...") | notify
     * @param  list<mixed>  $args
     */
    public function describe(string $op, string $name, array $args, mixed $result): string;
}
