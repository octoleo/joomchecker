# shellcheck shell=bash
_joomchecker_complete() {
    local current=${COMP_WORDS[COMP_CWORD]} previous=${COMP_WORDS[COMP_CWORD-1]} choices=''
    if (( COMP_CWORD > 1 )) && [[ $previous == '=' ]]; then
        previous=${COMP_WORDS[COMP_CWORD-2]}
    fi
    case "$previous" in
        --profile) choices='jed recommended strict jcb custom' ;;
        --format) choices='json markdown sarif' ;;
        --fail-on) choices='error warning notice never' ;;
        joomchecker|*/joomchecker) choices='check --help --version' ;;
        *)
            if [[ $current == -* ]]; then
                choices='--profile --config --fail-on --format --output --recursive --deep
                    --joomla --php --report-url --email --summary --sarif --version --help'
            fi
            ;;
    esac
    if [[ -n $choices ]]; then
        mapfile -t COMPREPLY < <(compgen -W "$choices" -- "$current")
    else
        COMPREPLY=()
    fi
}
complete -o default -F _joomchecker_complete joomchecker
