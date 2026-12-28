#!/usr/bin/env perl
# What the backups and the archive hold, for restore.sh, start.sh and backup.sh. Each restore begins a new timeline, with a higher
# number than all before: from there the database goes on differently, while the archive keeps the old one as well. restore.sh writes
# into the history of each since when it is in use, so the newest is always the one in use, and any moment belongs to exactly one.
# PostgreSQL alone would take the newest for every moment. Runs as the user postgres and changes nothing.
#   archive.pl choose latest|<moment with zone> [timeline]   prints: backup, timeline, number of its last file, position (in bytes) where it begins
#   archive.pl gaps                                          ends with 1 if something is missing that the next restore may need
#   archive.pl own <data directory>                          prints its timeline
#   archive.pl highest [<data directory>...]                 prints the highest timeline in the archive and in these
use strict;
use warnings FATAL => 'all'; # A guess would restore something else.
use JSON::PP;
use List::Util qw(max);
use Time::Local qw(timegm);

my $SEGMENT = 16 * 1024 * 1024;

sub refuse { print STDERR "$_\n" for @_; exit 1 }

sub pgbackrest {
    open(my $out, '-|', 'pgbackrest', '--stanza=medova', '--log-level-console=off', '--log-level-stderr=error', @_) or refuse('pgbackrest cannot be started.');
    local $/;
    my $all = <$out>;
    close($out) or refuse('The backups cannot be read.');
    return $all;
}

sub position { my ($high, $low) = map { hex } split m{/}, $_[0]; return $high * 2**32 + $low } # Of an LSN, in bytes.
sub number { return hex(substr($_[0], 8, 8)) * 256 + hex(substr($_[0], 16, 8)) }                 # Of a file, whatever its timeline.
sub timeline { return hex(substr($_[0], 0, 8)) }
sub local_time { my @t = gmtime($_[0] + 7200); return sprintf('%04d-%02d-%02d %02d:%02d:%02d+02', $t[5] + 1900, $t[4] + 1, @t[3, 2, 1, 0]) } # Libya.

# The history of a timeline is made when it begins, and stays beside the data. The control file knows the first one, which has none.
sub own {
    my ($data) = @_;
    my ($control) = (qx(LC_ALL=C pg_controldata -D '$data' 2>/dev/null) // '') =~ /TimeLineID:\s+(\d+)/;
    return max($control // 0, map { m{/([0-9A-F]{8})\.history$} ? hex $1 : 0 } glob("'$data'/pg_wal/*.history"));
}

my $command = shift // '';
if ($command eq 'own') { print own($ARGV[0]), "\n"; exit }

# With the wrong key pgBackRest quotes what it could not read, and that is not even JSON.
my $info = eval { decode_json(pgbackrest('--output=json', 'info'))->[0] };
refuse('The backups cannot be read, or there are none. Is this their key, and is their disk there?') if !$info || $info->{status}{code} != 0;
my @backups = sort { $a->{timestamp}{stop} <=> $b->{timestamp}{stop} } @{ $info->{backup} };
my $path = 'archive/medova/' . $info->{archive}[-1]{id};

# Which files each timeline has, the timelines before it with the place where it left each, and since when it is in use.
my (%has, %before, %since);
for my $name (keys %{ decode_json(pgbackrest('--output=json', '--recurse', 'repo-ls', $path)) }) {
    if ($name =~ m{(?:^|/)([0-9A-F]{24})-[0-9a-f]{40}}) {
        my $file = $1;
        $has{ timeline($file) }{ number($file) } = 1;
    } elsif ($name =~ m{(?:^|/)([0-9A-F]{8})\.history$}) {
        my $timeline = hex $1;
        my @lines = grep { /^\d/ } split /\n/, pgbackrest('repo-get', "$path/$name");
        $before{$timeline} = [map { [$1, position($2)] if /^(\d+)\s+([0-9A-F]+\/[0-9A-F]+)/ } @lines];
        $since{$timeline} = $1 if @lines && $lines[-1] =~ /in use since ([\d.]+)$/;
        $has{$timeline} //= {};
    }
}
$since{1} = 0;
my @timelines = sort { $a <=> $b } keys %has;

sub last_file { return (sort { $b <=> $a } keys %{ $has{ $_[0] } })[0] // 0 }

# The backups from which this timeline can be reached: its own, and those of an earlier one from before it was left.
sub backups_for {
    my ($timeline) = @_;
    my %left = map { $_->[0] => $_->[1] } @{ $before{$timeline} // [] };
    return grep {
        my $of = timeline($_->{archive}{stop});
        $of == $timeline || (defined $left{$of} && position($_->{lsn}{stop}) <= $left{$of})
    } @backups;
}

sub list {
    return 'The database was in use like this:', map {
        my $since = $since{ $timelines[$_] };
        "  timeline $timelines[$_]: since " . (!defined $since ? 'nobody knows when' : $since ? local_time($since) : 'the beginning') . ($_ == $#timelines ? ', and still' : '')
    } 0 .. $#timelines;
}

sub choose {
    my ($target, $named) = @_;
    my $moment;
    if ($target ne 'latest') {
        my ($y, $mo, $d, $h, $mi, $s, $fraction, $sign, $zh, $zm) = $target =~ /^(\d{4})-(\d\d)-(\d\d) (\d\d):(\d\d):(\d\d)(\.\d+)?([+-])(\d\d)(?::(\d\d))?$/
            or refuse("Write the moment with its zone, as '2027-01-31 14:05:00+02'.");
        $moment = eval { timegm($s, $mi, $h, $d, $mo - 1, $y) } // refuse('There is no such moment.');
        $moment += ($fraction // 0) - ($sign eq '-' ? -1 : 1) * ($zh * 3600 + ($zm // 0) * 60);
    }
    refuse('There is no archive.') if !@timelines;
    refuse("There is no timeline $named.", list()) if defined $named && !exists $has{$named};

    my $timeline = $named // $timelines[-1];
    refuse('That is before the first backup.', list()) if defined $moment && defined $since{ $timelines[0] } && $since{ $timelines[0] } > $moment;
    if (!defined $moment) {
        print STDERR map { "$_\n" } list(), "This takes the end of timeline $timeline. For the end of another, write its number after latest." if !defined $named && @timelines > 1;
    } else {
        for my $begun (reverse @timelines) { # The last that had begun by then.
            if (!defined $since{$begun}) { # Not made by restore.sh.
                refuse("Nobody wrote down since when timeline $begun is in use. Write the number of the one you mean after the moment.", list()) if !defined $named;
                last;
            }
            next if $since{$begun} > $moment;
            refuse("Timeline $named was not in use at that moment.", list()) if defined $named && $named != $begun;
            $timeline = $begun;
            last;
        }
    }

    my @from = grep { !defined $moment || $_->{timestamp}{stop} + 1 <= $moment } backups_for($timeline);
    # One with damaged pages cannot be restored. An older one leads to the same place, only more slowly.
    @from = grep { $ENV{MEDOVA_BACKUP} ? $_->{label} eq $ENV{MEDOVA_BACKUP} : !$_->{error} } @from;
    refuse('No backup leads to it.' . (@backups ? ' The oldest moment is ' . local_time($backups[0]{timestamp}{stop} + 1) . '.' : ''), list()) if !@from;
    # Its first file may not be there yet, but the way to its beginning must be.
    print "$from[-1]{label} $timeline ", max(last_file($timeline), map { int($_->[1] / $SEGMENT) } @{ $before{$timeline} // [] }), ' ', @{ $before{$timeline} // [] } ? $before{$timeline}[-1][1] : 0, "\n";
}

# pgbackrest verify does not notice a file that is gone. Needed is one file after another, from the start of a backup to now: on each
# timeline until the present one left it. What lies on a past that was given up does not count.
sub gaps {
    refuse('There is no backup.') if !@backups;
    my $now = timeline($backups[-1]{archive}{stop});
    refuse(sprintf('%08X.history is missing: without it nothing after the last restore can be restored.', $now)) if $now > 1 && !$before{$now};
    my @from = map { number($_->{archive}{start}) } backups_for($now);
    my ($start, $stop) = map { number($backups[-1]{archive}{$_}) } qw(start stop);
    my $end = max(last_file($now), $stop);
    my ($older, $broken, @missing) = (0, 0);
    for my $file ($from[0] .. $end) {
        my ($on) = ((map { $_->[0] } grep { $file < int($_->[1] / $SEGMENT) } @{ $before{$now} // [] }), $now);
        next if $has{$on}{$file};
        $broken = 1 if $file >= $start && $file <= $stop;
        # Only since the backup before this one: with an older gap one can live, and it goes away with the old backups.
        if ($file < $from[@from > 1 ? -2 : -1]) { $older++ } else { push @missing, sprintf('%08X%08X%08X', $on, int($file / 256), $file % 256) }
    }
    refuse('Missing in the archive: ' . join(' ', @missing[0 .. ($#missing > 4 ? 4 : $#missing)]) . '. ' . ($broken
        ? 'THE NEW BACKUP CANNOT BE RESTORED without it. Make another at once.'
        : 'The new backup is good, but not every moment between the one before it and now.')) if @missing;
    print "$older\n";
}

if ($command eq 'choose') { choose(@ARGV) } elsif ($command eq 'gaps') { gaps() } elsif ($command eq 'highest') { print max(0, @timelines, map { own($_) } @ARGV), "\n" } else { refuse('Unknown command.') }
