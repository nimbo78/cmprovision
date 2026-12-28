# BusyBox awk, Linux virtual terminal. Input is a read-only snapshot of tty1.
function at(y, x) { printf "\033[%d;%dH", top+y, left+x }
function paint(fg, bg) { printf "\033[0;1;3%d;4%dm", fg, bg }
function spaces(n) { printf "%s", substr(blank,1,n) }
function label(y, x, s, color) { at(y,x); paint(color,0); printf "%s",s }
function centre(y, s, color,    pad) {
    pad=int((width-length(s))/2)
    at(y,0); paint(color,0); spaces(pad); printf "%s",s; spaces(width-pad-length(s))
}
function banner(y, s, color,    i,j,k,g,x) {
    # Two character columns make a square on the standard 8x16 console.
    x = int((width - (length(s)*6-1)*2*unit)/2)
    for (j=0; j<7*unit; ++j) {
        at(y+j,0); paint(7,0); spaces(x)
        for (i=1; i<=length(s); ++i) {
            g = glyph[substr(s,i,1)]
            for (k=1; k<=5; ++k) {
                paint(7,substr(g,int(j/unit)*5+k,1)=="1" ? color : 0)
                spaces(2*unit)
            }
            paint(7,0)
            if (i<length(s)) spaces(2*unit)
        }
        spaces(width-x-(length(s)*6-1)*2*unit)
    }
}
# Match RunProgress::for using the frozen weights supplied with the project.
# Missing or invalid weights mean an older station: retain the step display.
function overall(stage, part,    n,i,steps,w,before,sum,active) {
    n=split("preinstall write verify postinstall firstboot",steps," ")
    if (split(plan,w," ")!=n) return -1
    for (i=1; i<=n; ++i) {
        if (w[i] !~ /^[0-9]+$/ || length(w[i])>9) return -1
        if (steps[i]==stage) { before=sum; active=w[i]+0 }
        sum+=w[i]
    }
    if (!active) return -1
    if (part<0) {
        part=elapsed/active
        if (part>0.99) part=0.99
    }
    return int(100*(before+part*active)/sum)
}
# Wrap before taking the tail so a long line cannot push its own cause off
# screen. Keep the offset of every line inside the log pane.
function logline(s,    tone,part,n) {
    sub(/[ ]+$/, "", s)
    if (s=="") return
    part=tolower(s)
    tone=6
    if (part ~ /failed|error|fatal|timeout|stuck|not present|i\/o fault/) tone=1
    else if (part ~ /success|link is up|fallback active/) tone=2
    else if (part ~ /waiting|retry|warning|link is down|no ethernet/) tone=3
    else if (part ~ /^cmprovision:/) tone=7
    while (length(s)>logwidth) {
        part=substr(s,1,logwidth)
        n=length(part)
        if (sub(/ [^ ]*$/, "", part) && length(part)>=int(logwidth/2)) n=length(part)
        line[++count]=substr(s,1,n); ink[count]=tone
        s=substr(s,n+1); sub(/^ +/,"",s)
    }
    if (length(s)) { line[++count]=s; ink[count]=tone }
}
function drawlog(    y,i,start,tone) {
    at(logtop,logx); paint(0,2); printf " LIVE LOG "
    label(logtop,logx+12,"tty1",6)
    at(logtop,logx+18); paint(0,5); spaces(page-logx-18)
    start=(count>capacity ? count-capacity+1 : 1)
    if (!count) logline("Waiting for console output")
    for (y=0; y<capacity; ++y) {
        i=start+y
        tone=(i==count && ink[i]==6 ? 7 : ink[i])
        label(logfirst+y,logx,(i==count ? "> " : "  "),(tone==1 ? 1 : 2))
        paint((i<=count ? tone : 6),0)
        printf "%s",line[i]
        spaces(logwidth-length(line[i]))
    }
}
BEGIN {
    glyph["0"]="01110100011001110101110011000101110"
    glyph["1"]="00100011000010000100001000010001110"
    glyph["2"]="01110100010000100010001000100011111"
    glyph["3"]="11110000010000101110000010000111110"
    glyph["4"]="00010001100101010010111110001000010"
    glyph["5"]="11111100001111000001000011000101110"
    glyph["6"]="00110010001000011110100011000101110"
    glyph["7"]="11111000010001000100010000100001000"
    glyph["8"]="01110100011000101110100011000101110"
    glyph["9"]="01110100011000101111000010001001100"
    glyph["%"]="11001110100001000100010000101110011"
    glyph["S"]="01111100001000001110000010000111110"
    glyph["D"]="11110100011000110001100011000111110"
    glyph["O"]="01110100011000110001100011000101110"
    glyph["N"]="10001100011100110101100111000110001"
    glyph["E"]="11111100001000011110100001000011111"
    glyph["F"]="11111100001000011110100001000010000"
    glyph["A"]="01110100011000111111100011000110001"
    glyph["I"]="11111001000010000100001000010011111"
    glyph["L"]="10000100001000010000100001000011111"
    glyph["U"]="10001100011000110001100011000101110"
    glyph["B"]="11110100011000111110100011000111110"
    glyph["R"]="11110100011000111110101001001010001"
    glyph["Y"]="10001100010101000100001000010000100"
    glyph["P"]="11110100011000111110100001000010000"
    glyph["T"]="11111001000010000100001000010000100"
    glyph["H"]="10001100011000111111100011000110001"
    blank=sprintf("%224s","")
    page=(cols>232 ? 224 : (cols>=94 ? cols-8 : 66))
    height=(rows>55 ? 53 : rows-2)
    left=int((cols-page)/2)+1
    top=int((rows-height)/2)+1
    wide=(cols>=128)
    width=(wide ? int((page-5)*0.44) : page)
    unit=(wide && width>=92 && rows>=45 ? 2 : 1)
    tight=(!wide && rows<30)
    logx=(wide ? width+5 : 0)
    logwidth=page-logx-2
    logtop=(wide ? 3 : (tight ? 14 : 18))
    logfirst=logtop+(tight ? 1 : 2)
    capacity=height-logfirst-(rows==23 && tight ? 1 : 2)
}
{
    # Redact the entire wrapped request, including subsequent tty1 rows.
    # Only ordinary console text reaches this pane, never private script files.
    gsub(/[^ -~]/, " ", $0)
    if (redact || tolower($0) ~ /https?:\/\/|authorization:|bearer |password|private key|[?&](serial|token)=/) {
        if (!redact && $0 ~ /^cmprovision: downloading the script from /)
            logline("cmprovision: downloading the script")
        if (!redact && $0 ~ /^Writing image from https?:\/\//)
            logline("Writing image to storage")
        redact=(stride>0 && length($0)==stride && $0 !~ / $/)
        next
    }
    logline($0)
}
END {
    incoming = link=="usb" ? "USB FALLBACK" : (link=="ethernet" ? "ETHERNET" : "USB BOOT")
    color=3; text="USB"; title="Starting Utility OS"
    hint="Keep power and USB connected"
    detail="Waiting for the station"
    progress=-1
    run=-1
    if (phase=="waiting_link") {
        title="Waiting for Ethernet"
        if (value ~ /^[0-9]+$/ && value+0<=60 && value+0>0) {
            text=sprintf("%02d",value)
            progress=int(100*(60-value)/60)
        }
        detail="Seconds until USB fallback"
    } else if (phase=="probing" || phase=="reconnect") {
        title="Checking USB fallback"
        detail=(phase=="reconnect" ? "Reconnecting USB" : "Waiting for USB reply (automatic)")
    } else if (phase=="dhcp") {
        text="ETH"; title="Getting a network address"
    } else if (phase=="script_download" || phase=="script_running" || phase=="progress") {
        title="Waiting for the project"; detail="Check the station dashboard for this module"
        if (link=="ethernet") text="ETH"
    } else if (phase=="preinstall" || phase=="eeprom" || phase=="postinstall" || phase=="reboot") {
        text="PREP"
        title=(phase=="eeprom" ? "Preparing the bootloader" : (phase=="postinstall" ? "Finishing installation" : "Preparing the module"))
        detail="Running setup steps"
        if (phase=="reboot") { title="Restarting"; detail="The station will check the installed system" }
        if (phase=="preinstall" || phase=="postinstall") {
            run=overall(phase,-1)
            if (run>=0) detail=title
        }
    } else if (phase=="write" || phase=="verify") {
        color=phase=="write" ? 4 : 6
        title=phase=="write" ? "Writing image" : "Verifying image"
        text=(link=="ethernet" ? "ETH" : "USB")
        detail="Reading progress from the module"
        if (value ~ /^[0-9]+$/ && total ~ /^[0-9]+$/ && total+0>0 && length(total)<17 && length(value)<17) {
            bytes=value*512
            if (bytes>total+0) bytes=total+0
            progress=int(100*bytes/total)
            run=overall(phase,bytes/total)
            if (run>=0)
                detail=sprintf("%s  %d%%  |  %.0f / %.0f MiB",title,progress,bytes/1048576,total/1048576)
            else
                detail=sprintf("%.0f / %.0f MiB   |   Current step", bytes/1048576,total/1048576)
            if (progress>99) progress=99
            text=progress "%"
        }
    } else if (phase=="done") {
        color=2; progress=100; text="DONE"; title="Completed"
        detail="Check the result on the station"
        hint="Disconnect power before moving jumpers"
    } else if (phase=="fail" || phase ~ /_refused$/) {
        color=1; text="FAIL"; title="Provisioning failed"
        detail="See the station dashboard for details"
        hint="Check the failure before retrying"
    } else if (phase=="stopped") {
        text="STOP"; title="Script ended"
        hint="Check the station before disconnecting"; detail="See the log for details"
    }

    if (run>=0) {
        title="Overall progress"
        progress=(run<100 ? run : 99)
        text=progress "%"
    }
    at(0,0); paint(0,3); printf " cm "
    label(0,6,"cmprovision   /   ",7)
    at(0,24); paint(7,0)
    if (tight) { printf "%s",title; spaces(28-length(title)) }
    else printf "UTILITY OS"
    at(0,page-12); paint(3,0); spaces(12-length(incoming)); printf "%s",incoming
    if (wide) {
        at(1,0); paint(0,5); spaces(page)
        for (r=logtop; r<height-2; ++r) { at(r,width+2); spaces(1) }
    }
    titleRow=(wide ? 3+int((height-5-(7*unit+8))/2) : 2)
    if (!tight) centre(titleRow,title,7)
    digits=(tight ? 2 : titleRow+2)
    banner(digits,text,color)
    below=digits+7*unit+1
    centre(below,detail,7)
    at(below+(tight ? 1 : 2),0)
    fill = progress>=0 ? int(width*progress/100) : 0
    if (fill) { paint(0,color); spaces(fill) }
    paint(7,5)
    spaces(width-fill)
    centre(below+(tight ? 2 : 4),hint,color)
    drawlog()
    keys="Alt+F1  Log       Alt+F2  Shell       Alt+F3  Status"
    label(height-1,int((page-length(keys))/2),keys,6)
    printf "\033[0m\033[H"
}
