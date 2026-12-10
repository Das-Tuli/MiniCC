import java.util.*;

public class Generics {
    enum Level { LOW, MID, HIGH }

    interface Visitor<T> { T visit(int x); }

    static abstract class Animal {
        protected String name;
        Animal(String name) { this.name = name; }
        abstract String sound();
        public String toString() { return name + " says " + sound(); }
    }

    static class Dog extends Animal {
        Dog() { super("Dog"); }
        String sound() { return "Woof"; }
    }

    static <T extends Comparable<T>> T maxOf(List<T> list) {
        T best = list.get(0);
        for (T t : list) if (t.compareTo(best) > 0) best = t;
        return best;
    }

    static int sum(int... xs) { int s = 0; for (int x : xs) s += x; return s; }

    private static final int LIMIT = 3;
    private int[][] grid = new int[2][3];

    public static void main(String[] args) throws Exception {
        List<Integer> nums = new ArrayList<>(Arrays.asList(3, 9, 4));
        System.out.println(maxOf(nums));
        Map<String, Integer> counts = new HashMap<>();
        counts.put("a", 1);
        for (Map.Entry<String, Integer> e : counts.entrySet()) System.out.println(e.getKey() + e.getValue());
        Level lv = Level.MID;
        switch (lv) { case LOW: break; case MID: System.out.println("mid"); break; default: break; }
        Animal a = new Dog();
        System.out.println(a);
        StringBuilder sb = new StringBuilder();
        for (int i = 0; i < LIMIT; i++) sb.append(i).append(',');
        System.out.println(sb.toString());
        int[] arr = {4, 2, 8};
        Arrays.sort(arr);
        System.out.println(Arrays.toString(arr) + " " + arr.length + " " + sum(1, 2, 3));
        double d = 10 / 4;
        long big = (long) d * 1000L;
        char c = (char) ('a' + 2);
        String s = null;
        if (s == null || s.isEmpty()) System.out.println("empty " + big + c);
        Generics g = new Generics();
        g.grid[1][2] = 7;
        Object o = g;
        if (o instanceof Generics) System.out.println("yes");
        int total = 0;
        outer:
        for (int i = 0; i < 3; i++) { for (int j = 0; j < 3; j++) { if (j == 2) continue outer; total += j; } }
        System.out.println(total);
        try { Object x = Integer.parseInt("12"); System.out.println(x); } catch (NumberFormatException ex) { System.out.println("nf"); } finally { System.out.println("done"); }
    }
}
