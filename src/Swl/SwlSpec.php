<?php

namespace Shirahcan\Pml\Swl;

/**
 * SWL as a model must write it (disposable helpers 05a): the language, the globals, the field declarations and the
 * rules of a run, in one text a product composes into its crafting session, then adds its own models and actions
 * (`HostCatalogue`). Kept beside the language so the teaching changes in the same release as the language does.
 */
final class SwlSpec
{
    public static function text(): string
    {
        return implode("\n", [
            'SWL is the server program behind each form of a helper page. It is JavaScript-like (PSL): const/let, functions and arrow functions, if/else, switch, for (const x of list), while, try/catch/finally, throw, template strings `Hi ${name}`, ?. and ??, spread and destructuring, numbers that are exact decimals. No imports, no network, no timers, no eval.',
            'It runs AS the person the helper is for, under their own permissions, in one database transaction: if anything throws, everything rolls back.',
            '',
            'FIELDS (the start of the program, before anything else): declare every field the form shows, then its custom checks:',
            '  input.amount = field.money({label: "Amount", currency: "CAD", min: 1, max: 500, required: true})',
            '  input.when = field.date({label: "New date", notBefore: today()})',
            '  validate(input.when, d => d != "2026-12-25", "We are closed that day.")',
            '  Types: field.text (minLength, maxLength), field.number (min, max, integer), field.money (currency, min, max; 2 decimals), field.date (notBefore, notAfter, YYYY-MM-DD), field.choice (options: ["a", {value, label}]), field.file (maxSizeMb, types: ["pdf"]), field.picker (model: a record the person can see). Every field takes label and required.',
            '  The page\'s <field name="x"> must match input.x. After the declarations, input.x is the person\'s checked value.',
            '',
            'READ: me (the person); db.<model>.find(id), db.<model>.where({field: value}, {order: "-field", limit: 20}), db.<model>.first({...}); record.field; record.relation (another record or a list the person can see).',
            'DO: actions.<name>(...) runs a registered action with its own policy. ⚠ Actions run LAST, after the whole program finished without an error, so the program never sees an action\'s result and nothing after an action can undo it. Put every check BEFORE you call an action.',
            'record.update({...}) only where a model has write rules. notify(person, "template", {...}) only for registered templates; it is sent after the run commits.',
            'SHOW: ui.say("text"), ui.table(rows, ["column", ...]), ui.list(items). today() is the person\'s date. money.format(amount, "CAD").',
            'REFUSE: throw fieldError("field", "What to fix") puts the message under that field; throw "A plain sentence" ends the run with that message. Write every message for the person, never code.',
            'Limits: steps, time, loops, rows read and call depth are capped; a cap or a refused permission can never be caught.',
        ]);
    }
}
