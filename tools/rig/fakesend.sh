#!/bin/bash
# rig sendmail: append the message to the log named first
log="$1"; { cat; printf '\n.\n'; } >> "$log"
