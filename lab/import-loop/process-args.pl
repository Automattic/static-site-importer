# Write a macOS process's arguments and environment as Linux has them in /proc:
# process-args.pl <pid> <dir> writes <dir>/cmdline and <dir>/environ, each
# value ended by a NUL. macOS keeps them in the sysctl kern.procargs2.<pid>.
use strict;
my ($pid, $dir) = @ARGV;
my ($mib, $buffer) = (pack('i3', 1, 49, $pid), "\0" x 1048576);
my $length = pack('Q', length $buffer);
syscall(202, $mib, 3, $buffer, $length, 0, 0) == 0 or die "kern.procargs2: $!";
$buffer = substr($buffer, 0, unpack('Q', $length));
my $count = unpack('i', $buffer);
# The count is followed by the executable's path, padded with NULs.
my @strings = split /\0/, substr($buffer, 4) =~ s/^[^\0]*\0+//r, -1;
my @arguments = splice @strings, 0, $count;
# The environment ends at the first empty string.
my @environment;
for (@strings) { last if $_ eq ''; push @environment, $_; }
for (['cmdline', \@arguments], ['environ', \@environment]) {
  open my $file, '>', "$dir/$_->[0]" or die "$dir/$_->[0]: $!";
  print $file map { "$_\0" } @{ $_->[1] };
  close $file or die "$dir/$_->[0]: $!";
}
