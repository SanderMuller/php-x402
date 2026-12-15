<?php declare(strict_types=1);

// Opt into the Tia engine for local runs only. CI keeps running the whole suite.
pest()->tia()->locally();
