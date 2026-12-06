<?php

namespace Shirahcan\Pml\Swl;

/** Internal to {@see Runner}: thrown inside the host's transaction so it rolls back when the program failed. */
final class RunFailed extends \RuntimeException {}
