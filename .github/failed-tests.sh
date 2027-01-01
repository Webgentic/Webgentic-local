#!/bin/bash
# After a failed run of the suite on GitHub: each failed test as a note on the run's page, and the end of the log.
# GitHub shows ten such notes for one step, so the first eight tests and the last lines of the log are said.
#
#   failed-tests.sh <the log of php tests/run.php>
log=${1:?the log}
[ -f "$log" ] || exit 0

# A value in a workflow command: %, line ends and (in a title) the signs that part its pieces are written as codes.
tr -d '\r' < "$log" | sed -n '/tests\{0,1\} FAILED:$/,$p' | awk '
    BEGIN { RS = "" }
    NR > 1 && NR <= 9 {
        n = split($0, line, "\n"); title = line[1]; sub(/^ +/, "", title); words = ""
        for (i = 2; i <= n; i++) { one = line[i]; sub(/^ +/, "", one); words = words (i > 2 ? "\n" : "") one }
        title = substr(title, 1, 200); words = substr(words, 1, 1500)
        gsub(/%/, "%25", title); gsub(/:/, "%3A", title); gsub(/,/, "%2C", title)
        gsub(/%/, "%25", words); gsub(/\n/, "%0A", words)
        print "::error title=" title "::" (words == "" ? "It failed." : words)
    }'
end=$(tail -n 12 "$log" | tr -d '\r' | cut -c1-300 | sed 's/%/%25/g' | awk '{ printf "%s%%0A", $0 }')
echo "::error title=The end of the test log::$end"
