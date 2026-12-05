<?php

namespace Shirahcan\Pml\Work;

/**
 * A tool that can say, in the assistant's own voice, what ONE call of it does, from that call's input (0.48.4). The work
 * card shows a need's `why`; when the model leaves it empty the loop used to write "I'm using write_demo.", which tells
 * the person watching nothing (2026-12-05: every write_demo call in a demo refresh read that way). This line is the
 * fallback only: the model's own `why` always wins.
 */
interface StatesItsStep extends WorkTool
{
    /**
     * One first-person line ("I am saving the demo "Sign-up" as a draft."), or '' to fall back to the plain one.
     *
     * @param  array<string, mixed>  $input
     */
    public function stepLine(array $input): string;
}
