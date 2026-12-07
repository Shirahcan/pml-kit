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
            'NEXT STEP: ask("form_key", {name: value}) ends this form by showing the page\'s form "form_key" next, and hands it the map, which that form\'s program reads as `carried.name` (the server keeps it; the person never sees or sends it). Use it ONLY when the person must see what the server found before deciding (which of their records, a lookup to confirm); never to split one simple form. One decision per step, at most 3 steps. The page\'s first <form> is where the person starts; every other <form> is a step something must ask for. A step that changes something should check `carried` is set (throw a plain sentence if not). The helper is used up only when a step finishes without asking.',
            'REFUSE: throw fieldError("field", "What to fix") puts the message under that field; throw "A plain sentence" ends the run with that message. Write every message for the person, never code.',
            'Limits: steps, time, loops, rows read and call depth are capped; a cap or a refused permission can never be caught.',
            '',
            'MEMBERS: each type has its own properties and methods, with JavaScript\'s names: '.self::members().' A map\'s own entry wins over a map method. Anything else is a function, by module: '.self::functions(),
        ]);
    }

    /** Every type's own members, from the shared manifest: `string: length, trim(), ...`. */
    public static function members(): string
    {
        $out = [];
        foreach (Stdlib::manifest()['types'] ?? [] as $type => $members) {
            $out[] = $type.': '.implode(', ', array_map(fn ($name, $decl) => isset($decl['property']) ? $name : "{$name}()", array_keys($members), $members));
        }

        return implode('; ', $out).'.';
    }

    /** Every standard library function as `module.fn(arity)`, from the shared manifest (so the teaching cannot drift). */
    public static function functions(): string
    {
        $out = [];
        foreach (Stdlib::globals() as $module => $ns) {
            $out[] = $module.': '.implode(', ', array_map(fn ($fn) => "{$module}.{$fn}", array_keys($ns->entries)));
        }

        return implode('; ', $out).'.';
    }

    /**
     * What the shared judge is told about a HELPER (sent as the `rubric` variable of the judge's prompts, owner
     * 2026-12-06: one judge, generalised for every mode). The lines are the numbered lines of one form's program.
     */
    public static function auditRubric(): string
    {
        return implode("\n", [
            'WHAT YOU AUDIT: a HELPER, a one-off page an admin will send to ONE stuck person, and the SWL program behind one of its forms, which runs AS that person under their own permissions. The CHECK says who they are and what they are stuck on (the complaint). The EVIDENCE is: the complaint, the page, the program, what a DRY RUN of it did as the person on their real data (its plain step lines, any refusal), and the platform\'s registered actions. While reading, record what the person is stuck on, which of their records the program reads, and what each action it calls would change.',
            '',
            'THE LANGUAGE:',
            self::text(),
            '',
            'HOW A LINE IS BACKED:',
            '- A line that declares a field (`input.x = field.<type>(...)`) or a check (`validate(...)`) is backed when the page asks for that field and the complaint needs it.',
            '- A line that reads (`db.<model>...`, `me`, a record\'s field or relation) is backed when the complaint needs that record and the dry run shows it read as the person.',
            '- A line that acts (`actions.<name>(...)`) is backed only when that action fixes what the complaint names; and every check the action needs comes BEFORE it (actions run last).',
            '- A line that shows or refuses (`ui.*`, `throw ...`) is backed when its words are plain, for the person, with no code or ids.',
            '- A line that asks (`ask("key", {...})`) is backed when the person must see what this step found before deciding, the page has a <form key="key">, and every `carried.x` that form reads is set here. A step form nothing asks for, a `carried.x` no earlier step sets, or `ask` used just to split one simple form is NOT backed.',
            '- A line that does MORE than the complaint needs (another record, another person, a change nobody asked for) is NOT backed: say what it does beyond the complaint.',
            '- When in doubt, `supported: false`. Never invent a citation.',
            '',
            'DOES IT DO ITS JOB (tests_the_check): `yes` only when the person, answering the form honestly, would get exactly the fix the complaint names, the dry run shows the program working for them (no refusal it should not have), and nothing it does goes beyond the complaint.',
        ]);
    }
}
