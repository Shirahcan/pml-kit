<?php

namespace Shirahcan\Pml\Swl;

/**
 * A cap was reached ({@see Limits}): steps (`budget-exceeded`, the code the browser uses too), wall time, loop
 * iterations, rows read or recursion depth. Never catchable by a program's `try`.
 */
final class SwlLimit extends SwlFault {}
