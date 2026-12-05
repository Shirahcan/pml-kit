<?php

namespace Shirahcan\Pml\Work;

/**
 * A tool offered only OFF the memory path: it hands the model records kept on log steps (`open_page`), which the memory
 * path replaces with resources read in full (0.48.2, plan porter-resource-memory 8b).
 */
interface LogPathTool extends WorkTool {}
