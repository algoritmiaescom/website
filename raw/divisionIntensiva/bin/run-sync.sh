#!/bin/sh
set -u
umask 077

site=/home/algoritmia.escom.ipn.mx
log="$site/.divisionintensiva/sync.log"
php=/usr/local/lsws/lsphp81/bin/php
sync="$site/public_html/divisionIntensiva/bin/sync.php"

{
    printf '%s Inicio de sincronización\n' "$(date -Is)"
    "$php" "$sync"
    result=$?
    printf '%s Fin de sincronización (código %s)\n' "$(date -Is)" "$result"
    exit "$result"
} >> "$log" 2>&1
